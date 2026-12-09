const API_BASE = import.meta.env.VITE_API_URL ?? '/api'

const AUTH_STORAGE_KEY = 'omtek_auth'
const AUTH_CLEARED_EVENT = 'omtek:auth-cleared'

/** Erreur spécifique pour les erreurs d'authentification (401) */
export class UnauthorizedError extends Error {
  constructor(message: string = 'Authentification requise') {
    super(message)
    this.name = 'UnauthorizedError'
  }
}

export interface User {
  id: number
  email: string
  firstName: string
  lastName: string
  roles: string[]
  /** Droits fins donnes par un admin (ROLE_PERM_*), aussi presents dans roles */
  permissions?: string[]
  emailVerified: boolean
}

export interface AuthData {
  token: string
  expiresAt: string
  user: User
}

function emitAuthCleared(): void {
  if (typeof window !== 'undefined') {
    window.dispatchEvent(new Event(AUTH_CLEARED_EVENT))
  }
}

/** Récupère le token stocké (sans valider la session). */
export function getStoredToken(): string | null {
  try {
    const raw = localStorage.getItem(AUTH_STORAGE_KEY)
    if (!raw) return null
    const data = JSON.parse(raw) as AuthData
    if (!data.token) return null
    const exp = data.expiresAt ? new Date(data.expiresAt).getTime() : 0
    if (exp && exp < Date.now()) {
      clearStoredAuth()
      return null
    }
    return data.token
  } catch {
    return null
  }
}

/** Stocke les données d'authentification. */
export function setStoredAuth(data: AuthData): void {
  localStorage.setItem(AUTH_STORAGE_KEY, JSON.stringify(data))
}

/** Supprime les données d'authentification. */
export function clearStoredAuth(): void {
  localStorage.removeItem(AUTH_STORAGE_KEY)
  emitAuthCleared()
}

export function onAuthCleared(listener: () => void): () => void {
  if (typeof window === 'undefined') {
    return () => {}
  }
  window.addEventListener(AUTH_CLEARED_EVENT, listener)
  return () => {
    window.removeEventListener(AUTH_CLEARED_EVENT, listener)
  }
}

/** Fetch avec en-tête Authorization si token disponible. */
export async function apiFetch(
  url: string,
  options: RequestInit = {}
): Promise<Response> {
  const token = getStoredToken()
  const headers = new Headers(options.headers)
  if (token) headers.set('Authorization', `Bearer ${token}`)
  if (!headers.has('Content-Type') && options.body && typeof options.body === 'string') {
    headers.set('Content-Type', 'application/json')
  }
  const response = await fetch(url, { ...options, headers })
  if (response.status === 401) {
    clearStoredAuth()
    throw new UnauthorizedError('Veuillez vous connecter pour accéder à cette page')
  }
  return response
}

export interface OperationNotificationSettings {
  recipient: string
  cc: string[]
}

export interface OperationNotification {
  id: number
  type: 'intervention' | 'stock' | 'delivery'
  createdAt: string
  status: string
}

const operationNotificationSettingsPath = '/admin/operation-notifications'

async function operationNotificationJson<T>(res: Response, fallback: string): Promise<T> {
  const body = await res.json().catch(() => null)
  if (!res.ok) throw new Error(typeof body?.error === 'string' ? body.error : fallback)
  return body as T
}

export async function fetchOperationNotificationSettings(signal?: AbortSignal): Promise<OperationNotificationSettings> {
  const res = await apiFetch(API_BASE + operationNotificationSettingsPath, { signal })
  return operationNotificationJson(res, 'Impossible de charger les paramètres.')
}

export async function saveOperationNotificationSettings(settings: OperationNotificationSettings): Promise<OperationNotificationSettings> {
  const res = await apiFetch(API_BASE + operationNotificationSettingsPath, {
    method: 'PUT',
    body: JSON.stringify(settings),
  })
  return operationNotificationJson(res, 'Impossible d’enregistrer les paramètres.')
}

export async function fetchOperationNotifications(
  scope: 'sites' | 'interventions',
  id: number,
  signal?: AbortSignal,
): Promise<OperationNotification[]> {
  const res = await apiFetch(`${API_BASE}/${scope}/${id}/operation-notifications`, { signal })
  return operationNotificationJson(res, 'Impossible de charger les documents PDF.')
}

export async function downloadOperationNotificationPdf(id: number): Promise<Blob> {
  const res = await apiFetch(`${API_BASE}/operation-notifications/${id}/pdf`)
  if (!res.ok) throw new Error('Impossible de télécharger le PDF.')
  return res.blob()
}

export async function retryOperationNotification(id: number): Promise<OperationNotification> {
  const res = await apiFetch(`${API_BASE}/admin/operation-notifications/${id}/retry`, { method: 'POST' })
  return operationNotificationJson(res, 'Impossible de relancer l’envoi.')
}

// --- Auth API ---

export interface LoginResponse {
  token: string
  expiresAt: string
  user: User
}

export async function login(email: string, password: string): Promise<LoginResponse> {
  const loginUrl = `${API_BASE}/auth/login`
  const res = await fetch(loginUrl, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email: email.trim(), password }),
  })
  const rawBody = await res.text()
  let data: unknown = null

  if (rawBody) {
    try {
      data = JSON.parse(rawBody)
    } catch {
      data = null
    }
  }

  if (!res.ok) {
    const apiError = typeof (data as { error?: unknown } | null)?.error === 'string'
      ? ((data as { error: string }).error).trim()
      : ''

    if (apiError) {
      throw new Error(apiError)
    }

    if (res.status === 404) {
      throw new Error(`Endpoint login introuvable (POST ${loginUrl}). Verifiez le routage /api vers Symfony.`)
    }

    if (rawBody) {
      const compactBody = rawBody
        .replace(/<[^>]+>/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
      if (compactBody) {
        throw new Error(`Erreur API login (${res.status}): ${compactBody.slice(0, 220)}`)
      }
    }

    const fallback = res.status === 401
      ? 'Identifiants invalides'
      : `Erreur API login (${res.status}${res.statusText ? ` ${res.statusText}` : ''})`
    throw new Error(fallback)
  }

  if (!data || typeof data !== 'object') {
    throw new Error('Reponse login invalide (payload JSON attendu)')
  }

  return data as LoginResponse
}

export async function logout(): Promise<void> {
  const token = getStoredToken()
  if (token) {
    try {
      await apiFetch(`${API_BASE}/auth/logout`, { method: 'POST' })
    } catch {
      /* ignore */
    }
    clearStoredAuth()
  }
}

export async function fetchMe(): Promise<User> {
  const res = await apiFetch(`${API_BASE}/auth/me`)
  const data = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((data?.error as string) || 'Non authentifié')
  return data
}

export async function verifyEmailChange(token: string, value: string): Promise<void> {
  const res = await fetch(`${API_BASE}/auth/verify`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token, type: 'email', value }),
  })
  const data = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((data?.error as string) || 'Vérification échouée')
}

export async function verifyPasswordChange(token: string, newPassword: string): Promise<void> {
  const res = await fetch(`${API_BASE}/auth/verify`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token, type: 'password', newPassword }),
  })
  const data = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((data?.error as string) || 'Vérification échouée')
}

// --- User / Profil API ---

export async function fetchProfile(): Promise<User> {
  const res = await apiFetch(`${API_BASE}/users/me`)
  const data = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((data?.error as string) || 'Erreur chargement profil')
  return data
}

export interface ProfileUpdate {
  firstName?: string
  lastName?: string
  email?: string
  currentPassword?: string
  newPassword?: string
}

export async function updateProfile(patch: ProfileUpdate): Promise<User> {
  const res = await apiFetch(`${API_BASE}/users/me`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(patch),
  })
  const data = await res.json().catch(() => ({}))
  if (!res.ok) {
    const err = (data?.error as string) || (data?.errors ? JSON.stringify(data.errors) : 'Erreur mise à jour')
    throw new Error(err)
  }
  return data.user ?? data
}

export interface UserCreatePayload {
  email: string
  password?: string
  firstName: string
  lastName: string
  roles: string[]
}

export interface CreateUserResponse {
  user: User
  mailSent: boolean
  warning: string | null
}

export async function fetchUsers(): Promise<User[]> {
  const res = await apiFetch(`${API_BASE}/users`)
  const body = await res.json().catch(() => [])
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur chargement utilisateurs')
  }
  return body
}

export async function createUser(data: UserCreatePayload): Promise<CreateUserResponse> {
  const res = await apiFetch(`${API_BASE}/users`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    const err = (body?.error as string) || (body?.errors ? JSON.stringify(body.errors) : 'Erreur creation utilisateur')
    throw new Error(err)
  }

  if (body && typeof body === 'object') {
    const mailSent = (body as { mailSent?: boolean }).mailSent !== false
    const warning = typeof (body as { warning?: unknown }).warning === 'string'
      ? (body as { warning: string }).warning
      : null

    if ('user' in body) {
      return {
        user: (body as { user: User }).user,
        mailSent,
        warning,
      }
    }

    return {
      user: body as User,
      mailSent,
      warning,
    }
  }

  return { user: body as User, mailSent: true, warning: null }
}

export async function deleteUser(userId: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/users/${userId}`, {
    method: 'DELETE',
  })
  if (!res.ok) {
    const body = await res.json().catch(() => ({}))
    const err = (body?.error as string) || 'Erreur suppression utilisateur'
    throw new Error(err)
  }
}

export interface UserAccessUpdate {
  role?: 'ROLE_ADMIN' | 'ROLE_TECH'
  permissions?: string[]
}

export async function updateUserAccess(userId: number, patch: UserAccessUpdate): Promise<User> {
  const res = await apiFetch(`${API_BASE}/users/${userId}/access`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(patch),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((body?.error as string) || 'Erreur mise a jour des droits')
  return body as User
}

// --- Coffre personnel (profil) ---

export type VaultEntryType = 'NOTE' | 'CREDENTIAL'

export interface VaultEntry {
  id: number
  type: VaultEntryType
  title: string
  username: string | null
  url: string | null
  notes: string | null
  hasSecret: boolean
  createdAt: string
  updatedAt: string
  /** Present si l'element ne peut pas etre dechiffre (cle serveur changee) */
  unreadable?: boolean
}

export interface VaultEntryPayload {
  type?: VaultEntryType
  title?: string
  username?: string | null
  url?: string | null
  notes?: string | null
  /** Absent = inchange, '' = supprimer le mot de passe */
  secret?: string
}

export class VaultLockedError extends Error {}

async function vaultJson<T>(res: Response, fallback: string): Promise<T> {
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    if (res.status === 403 && body?.locked) throw new VaultLockedError((body?.error as string) || 'Coffre verrouille')
    throw new Error((body?.error as string) || fallback)
  }
  return body as T
}

export async function fetchVault(): Promise<VaultEntry[]> {
  const res = await apiFetch(`${API_BASE}/users/me/vault`)
  return vaultJson<VaultEntry[]>(res, 'Erreur chargement du coffre')
}

export async function createVaultEntry(payload: VaultEntryPayload): Promise<VaultEntry> {
  const res = await apiFetch(`${API_BASE}/users/me/vault`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  })
  return vaultJson<VaultEntry>(res, 'Erreur enregistrement')
}

export async function updateVaultEntry(id: number, payload: VaultEntryPayload): Promise<VaultEntry> {
  const res = await apiFetch(`${API_BASE}/users/me/vault/${id}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  })
  return vaultJson<VaultEntry>(res, 'Erreur enregistrement')
}

export async function deleteVaultEntry(id: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/users/me/vault/${id}`, { method: 'DELETE' })
  if (!res.ok) await vaultJson<unknown>(res, 'Erreur suppression')
}

export async function unlockVault(password: string): Promise<{ unlockToken: string; expiresAt: string }> {
  const res = await apiFetch(`${API_BASE}/users/me/vault/unlock`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ password }),
  })
  return vaultJson(res, 'Deverrouillage impossible')
}

export async function lockVault(): Promise<void> {
  await apiFetch(`${API_BASE}/users/me/vault/lock`, { method: 'POST' }).catch(() => undefined)
}

export async function revealVaultSecret(id: number, unlockToken: string): Promise<string> {
  const res = await apiFetch(`${API_BASE}/users/me/vault/${id}/secret`, {
    method: 'POST',
    headers: { 'X-Vault-Unlock': unlockToken },
  })
  const body = await vaultJson<{ secret: string }>(res, 'Mot de passe indisponible')
  return body.secret
}

// --- Contacts ---

export interface ContactSiteLink {
  linkId?: number | null
  id: number | null
  nom: string
  role: string | null
  favorite: boolean
  notes: string | null
}

export interface ContactEmailAddress {
  label: string | null
  address: string
}

export interface ContactPhoneNumber {
  type: string
  number: string
}

export type ContactAddress = Record<string, string>

export interface ContactItem {
  id: number
  exchangeId: string | null
  displayName: string
  firstName: string | null
  lastName: string | null
  email: string | null
  emailAddresses: ContactEmailAddress[]
  mobilePhone: string | null
  businessPhone: string | null
  phoneNumbers: ContactPhoneNumber[]
  companyName: string | null
  jobTitle: string | null
  businessAddress: ContactAddress | null
  homeAddress: ContactAddress | null
  otherAddress: ContactAddress | null
  notes: string | null
  syncedAt: string | null
  sites: ContactSiteLink[]
  createdAt: string
  updatedAt: string
}

export interface ContactSearchParams {
  page?: number
  limit?: number
  q?: string
  onlyFavorites?: boolean
}

export interface ContactsPageResponse {
  data: ContactItem[]
  pagination: {
    page: number
    limit: number
    total: number
    totalPages: number
  }
}

export interface ContactSyncConfigStatus {
  enabled: boolean
  configured: boolean
  missing: string[]
  contactsUserIdConfigured: boolean
  contactsFolderIdConfigured: boolean
  caCertPathConfigured: boolean
  caCertPathValid: boolean | null
}

export interface ContactSyncStatus {
  configured: ContactSyncConfigStatus
  contacts: {
    total: number
    lastSyncedAt: string | null
  }
}

export interface ContactSyncStats {
  fetched: number
  created: number
  updated: number
  unchanged: number
  skipped: number
}

export interface ContactSyncResponse {
  success: boolean
  dryRun: boolean
  message?: string
  error?: string
  stats?: ContactSyncStats
  configured: ContactSyncConfigStatus
  syncedAt?: string
}

export interface ContactSyncRequest {
  dryRun?: boolean
  batchSize?: number
  maxContacts?: number | null
}

export async function fetchContacts(params?: ContactSearchParams): Promise<ContactsPageResponse> {
  const sp = new URLSearchParams()
  if (params?.page != null) sp.set('page', String(params.page))
  if (params?.limit != null) sp.set('limit', String(params.limit))
  if (params?.q) sp.set('q', params.q)
  if (params?.onlyFavorites) sp.set('onlyFavorites', 'true')
  const qs = sp.toString()
  const res = await apiFetch(`${API_BASE}/contacts${qs ? `?${qs}` : ''}`)
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur chargement contacts')
  }
  if (Array.isArray(body)) {
    return {
      data: body,
      pagination: {
        page: 1,
        limit: body.length,
        total: body.length,
        totalPages: 1,
      },
    }
  }
  return {
    data: Array.isArray(body?.data) ? body.data : [],
    pagination: body?.pagination ?? { page: 1, limit: params?.limit ?? 20, total: 0, totalPages: 1 },
  }
}

export async function fetchContactSyncStatus(): Promise<ContactSyncStatus> {
  const res = await apiFetch(`${API_BASE}/contacts/sync-status`)
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur statut synchronisation contacts')
  }

  return body as ContactSyncStatus
}

export async function syncContacts(data: ContactSyncRequest = {}): Promise<ContactSyncResponse> {
  const res = await apiFetch(`${API_BASE}/contacts/sync`, {
    method: 'POST',
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur synchronisation contacts')
  }

  return body as ContactSyncResponse
}

// --- Items (legacy, pour compat) ---

export interface Item {
  id: number
  title: string
  description: string | null
  createdAt: string
}

// --- Sites / Imprimantes / Rapports / Alertes ---

export interface Site {
  id: number
  nom: string
  isHidden?: boolean
  hasTAlert?: boolean
  createdAt: string
}

export interface Imprimante {
  id: number
  numeroSerie: string | null
  isManual: boolean
  serialConflictSites?: { id: number; nom: string }[]
  modele: string
  modeleId?: number | null
  constructeur: string
  emplacement: string | null
  gerer: boolean
  color: boolean
  ipAddress: string | null
  site: { id: number; nom: string } | null
  lastReport: {
    dateScan: string | null
    lastScanDate: string | null
    blackLevel: string | null
    cyanLevel: string | null
    magentaLevel: string | null
    yellowLevel: string | null
    wasteLevel: string | null
  } | null
  createdAt: string
  updatedAt: string
}

export interface RapportImprimante {
  id: number
  lastScanDate: string | null
  siteSnapshot?: { id: number; nom: string } | null
  assignmentId?: number | null
  monoLifeCount: string | null
  colorLifeCount: string | null
  blackLevel: string | null
  cyanLevel: string | null
  magentaLevel: string | null
  yellowLevel: string | null
  wasteLevel: string | null
  createdAt: string
}

export interface PrinterAssignment {
  id: number
  site: { id: number; nom: string } | null
  status: string
  startedAt: string
  endedAt: string | null
  source: string
  notes: string | null
  createdAt: string
  updatedAt: string
}

export interface TonerReplacementEvent {
  id: number
  color: string
  sourceType: string
  detectedAt: string
  levelBefore: number | null
  levelAfter: number | null
  mailReportedAt: string | null
  mailLevelAfter: number | null
  counterValue: number | null
  previousCounterValue: number | null
  copiesSincePrevious: number | null
  piece: {
    id: number | null
    reference: string
    libelle: string
    categorie: string
    variant: string | null
  } | null
  stockMovementId: number | null
  sourceAlerteId: number | null
  sourceRapportId: number | null
}

export interface TonerAnalyticsOverview {
  totalCycles: number
  printersWithCycles: number
  cyclesWithCounter: number
  counterCoveragePercent: number
  averageCopiesPerCycle: number | null
  medianCopiesPerCycle: number | null
  periodLabel: string
}

export interface TonerAnalyticsPrinterYield {
  printerId: number
  numeroSerie: string
  modele: string
  site: {
    id: number | null
    nom: string | null
  }
  cycles: number
  averageCopiesPerCycle: number | null
  minCopiesPerCycle: number | null
  maxCopiesPerCycle: number | null
  cyclesWithCounter: number
  withoutStockMovement: number
  lastReplacementAt: string | null
}

export interface TonerAnalyticsColorYield {
  color: string
  cycles: number
  cyclesWithCounter: number
  averageCopiesPerCycle: number | null
  minCopiesPerCycle: number | null
  maxCopiesPerCycle: number | null
}

export interface TonerAnalyticsDetectionQuality {
  totalCycles: number
  sourceBreakdown: Array<{
    sourceType: string
    count: number
    sharePercent: number
  }>
  counterCoveragePercent: number
  cyclesWithoutStockMovement: number
}

export interface TonerAnalyticsRiskSignals {
  activeTonerAlerts: Array<{
    id: number
    alertAt: string | null
    numeroSerie: string
    modele: string
    site: { id: number | null; nom: string | null }
    motifAlerte: string
    piece: string
    niveauPourcent: number | null
    printerId: number | null
  }>
  lowSiteTonerStocks: Array<{
    stockId: number
    quantite: number
    scope: string
    updatedAt: string | null
    site: { id: number; nom: string }
    piece: { id: number; reference: string; libelle: string; variant: string | null }
  }>
}

export interface TonerAnalyticsMonthlyPoint {
  month: string
  cycles: number
  cyclesWithCounter: number
  averageCopiesPerCycle: number | null
}

export interface TonerAnalyticsPayload {
  generatedAt: string
  window: {
    days: number
    since: string
  }
  overview: TonerAnalyticsOverview
  yieldByPrinter: TonerAnalyticsPrinterYield[]
  yieldByColor: TonerAnalyticsColorYield[]
  detectionQuality: TonerAnalyticsDetectionQuality
  riskSignals: TonerAnalyticsRiskSignals
  monthlyTrend: TonerAnalyticsMonthlyPoint[]
}

export interface Alerte {
  id: number
  messageId?: string | null
  source?: string
  sourceLabel?: string
  sujet: string
  expediteur: string
  recuLe: string | null
  site: string
  modeleImprimante: string
  numeroSerie: string
  motifAlerte: string
  piece: string
  niveauPourcent: number | null
  /** true = visible dans les vues terrain */
  active?: boolean
  /** compat API historique */
  ignorer?: boolean
  autoDeactivated?: boolean
  activeManualOverride?: boolean | null
  ruleMode?: string | null
  ruleReason?: string | null
  ruleScore?: number | null
  ruleStockQuantity?: number | null
  ruleEvaluatedAt?: string | null
  imprimante?: {
    id: number | null
    numeroSerie: string
    site: {
      id: number
      nom: string
    } | null
  } | null
  createdAt: string
}

export interface DashboardTechnicienSiteAlerte {
  siteId: number
  siteName: string
  printerCount: number
  alertCount: number
  lastAlertAt: string | null
}

export interface DashboardTechnicienSiteSansRemontee {
  siteId: number
  siteName: string
  printerCount: number
  lastScanAt: string | null
  daysWithoutData: number | null
  neverReported: boolean
}

export interface DashboardTechnicienIntervention {
  id: number
  title: string
  type: string
  statut: string
  priorite: string
  billingStatus: string | null
  site: {
    id: number
    nom: string
  }
  assignedTo: {
    id: number
    firstName: string
    lastName: string
  } | null
  createdAt: string | null
  startedAt: string | null
}

export interface DashboardTechnicienStockCritique {
  stockId: number
  quantite: number
  updatedAt: string | null
  site: {
    id: number
    nom: string
  }
  piece: {
    id: number
    reference: string
    refBis: string | null
    libelle: string
    categorie: string
    variant?: string | null
    nature?: string | null
    modeles?: ModeleItemSimple[]
  }
}

export interface DashboardTechnicienAlerteMail {
  id: number
  site: {
    id: number | null
    nom: string
  } | null
  numeroSerie: string
  motifAlerte: string
  piece: string
  niveauPourcent: number | null
  active: boolean
  recuLe: string | null
}

export interface DashboardTechnicien {
  generatedAt: string
  thresholdDaysWithoutData: number
  criticalStockThreshold: number
  summary: {
    sitesWithAlerts: number
    sitesWithoutData: number
    openInterventions: number
    criticalStocks: number
  }
  sitesWithAlerts: DashboardTechnicienSiteAlerte[]
  sitesWithoutData: DashboardTechnicienSiteSansRemontee[]
  openInterventions: DashboardTechnicienIntervention[]
  criticalStocks: DashboardTechnicienStockCritique[]
  latestAlertes: DashboardTechnicienAlerteMail[]
}

export interface InterventionItem {
  id: number
  type: string
  source: string
  priorite: string
  statut: string
  billingStatus: string | null
  approvalStatus?: string
  archived: boolean
  title: string
  description: string | null
  notesTech: string | null
  interventionDurationMinutes?: number | null
  interventionLaborCostHt?: string | null
  interventionPartsCostHt?: string | null
  interventionTravelCostHt?: string | null
  interventionTotalCostHt?: string | null
  interventionBillingNotes?: string | null
  site: {
    id: number
    nom: string
    isHidden?: boolean | null
  }
  imprimante: {
    id: number
    numeroSerie: string | null
    modele: string
  } | null
  createdBy: {
    id: number
    email: string | null
    firstName: string
    lastName: string
  }
  assignedTo: {
    id: number
    email: string | null
    firstName: string
    lastName: string
  } | null
  sourceAlerteId: number | null
  startedAt: string | null
  closedAt: string | null
  submittedAt?: string | null
  approvedAt?: string | null
  approvedBy?: {
    id: number
    email: string | null
    firstName: string
    lastName: string
  } | null
  approvalNote?: string | null
  archivedAt: string | null
  createdAt: string
  updatedAt: string
  stockMovements?: StockMovementItem[]
  deliveryPieces?: { reference: string; refBis: string | null; variant: string | null }[]
}

export interface InterventionFilters {
  statut?: string
  billingStatus?: string
  approvalStatus?: string
  archived?: 'all' | 'true' | 'false'
  siteId?: number
}

export interface InterventionCreatePayload {
  siteId: number
  type: string
  imprimanteId?: number | null
  title?: string
  description?: string | null
  notesTech?: string | null
  source?: string
  priorite?: string
  statut?: string
  startedAt?: string | null
  closedAt?: string | null
  billingStatus?: string
  interventionDurationMinutes?: number | null
  interventionLaborCostHt?: string | null
  interventionPartsCostHt?: string | null
  interventionTravelCostHt?: string | null
  interventionBillingNotes?: string | null
}

export interface InterventionUpdatePayload {
  imprimanteId?: number | null
  title?: string
  description?: string | null
  notesTech?: string | null
  source?: string
  priorite?: string
  billingStatus?: string
  statut?: string
  startedAt?: string | null
  closedAt?: string | null
  archived?: boolean
  interventionDurationMinutes?: number | null
  interventionLaborCostHt?: string | null
  interventionPartsCostHt?: string | null
  interventionTravelCostHt?: string | null
  interventionBillingNotes?: string | null
}

export async function fetchSites(): Promise<Site[]> {
  const res = await apiFetch(`${API_BASE}/sites`)
  if (!res.ok) throw new Error('Erreur chargement des sites')
  return res.json()
}

export async function createSite(nom: string): Promise<{ id: number }> {
  const res = await apiFetch(`${API_BASE}/sites`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ nom }),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error(body.error || 'Impossible de créer le site.')
  return body
}

export async function updateSiteVisibility(siteId: number, isHidden: boolean): Promise<Site> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/visibility`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ isHidden }),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur mise a jour visibilite du site')
  }
  return body
}

export interface SiteDeletionPreview {
  site: { id: number; nom: string }
  deletable: boolean
  blockers: {
    contrats: number
    lignesContrat: number
    lignesFacturation: number
    interventions: number
  }
  deleted: {
    imprimantes: number
    rapports: number
    alertes: number
    affectations: number
    evenementsToner: number
    stocks: number
    fichiers: number
    notes: number
    identifiants: number
    notscans: number
    contacts: number
  }
  imprimantes: { id: number; numeroSerie: string | null; modele: string }[]
}

export async function fetchSiteDeletionPreview(siteId: number): Promise<SiteDeletionPreview> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/deletion-preview`)
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur chargement apercu suppression')
  }
  return body as SiteDeletionPreview
}

export async function deleteSite(siteId: number, confirmName: string): Promise<void> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}`, {
    method: 'DELETE',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ confirmName }),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur suppression du site')
  }
}

export async function fetchDashboardTechnicien(): Promise<DashboardTechnicien> {
  const res = await apiFetch(`${API_BASE}/dashboard/technicien`)
  if (!res.ok) throw new Error('Erreur chargement du tableau de bord')
  return res.json()
}

export async function fetchInterventions(filters?: InterventionFilters): Promise<InterventionItem[]> {
  const sp = new URLSearchParams()
  if (filters?.statut) sp.set('statut', filters.statut)
  if (filters?.billingStatus) sp.set('billingStatus', filters.billingStatus)
  if (filters?.approvalStatus) sp.set('approvalStatus', filters.approvalStatus)
  if (filters?.archived) sp.set('archived', filters.archived)
  if (filters?.siteId != null) sp.set('siteId', String(filters.siteId))
  const qs = sp.toString()
  const url = `${API_BASE}/interventions` + (qs ? `?${qs}` : '')
  const res = await apiFetch(url)
  if (!res.ok) throw new Error('Erreur chargement des interventions')
  return res.json()
}

export type AlertRuleMode = 'CURRENT_RULE' | 'MULTI_PRINTER' | 'STOCK_FILTER_DISABLED'

export interface AlertRuleThreshold {
  id?: number | null
  minPercent: number
  maxPercent: number
  label: string
  weight: number
  sortOrder?: number
}

export interface AlertRuleConfig {
  id: number | null
  mode: AlertRuleMode
  minPrinters: number
  simpleStatusOnly: boolean
  thresholds: AlertRuleThreshold[]
  updatedAt: string
}

export interface AlertRuleSimulation {
  rows: Array<{
    niveauPourcent: number
    weight: number
  }>
  score: number
  stockQuantity: number
  active: boolean
}

export async function fetchIntervention(id: number): Promise<InterventionItem> {
  const res = await apiFetch(`${API_BASE}/interventions/${id}`)
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur chargement intervention')
  }
  return body
}

export async function createIntervention(data: InterventionCreatePayload): Promise<InterventionItem> {
  const res = await apiFetch(`${API_BASE}/interventions`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur creation intervention')
  }
  return body
}

export async function updateIntervention(id: number, data: InterventionUpdatePayload): Promise<InterventionItem> {
  const res = await apiFetch(`${API_BASE}/interventions/${id}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur mise a jour intervention')
  }
  return body
}

export async function submitInterventionForApproval(id: number): Promise<InterventionItem> {
  const res = await apiFetch(`${API_BASE}/interventions/${id}/submit`, {
    method: 'POST',
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur soumission intervention')
  }
  return body
}

export async function approveIntervention(id: number, approvalNote?: string): Promise<InterventionItem> {
  const res = await apiFetch(`${API_BASE}/interventions/${id}/approve`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ approvalNote: approvalNote ?? '' }),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur validation intervention')
  }
  return body
}

export async function rejectIntervention(id: number, approvalNote: string): Promise<InterventionItem> {
  const res = await apiFetch(`${API_BASE}/interventions/${id}/reject`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ approvalNote }),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur rejet intervention')
  }
  return body
}

// --- Contrats / Facturation ---

export interface ContractItem {
  id: number
  reference: string
  libelle: string
  periodicite: 'MONTHLY' | 'QUARTERLY' | 'SEMIANNUAL' | 'YEARLY'
  statut: 'DRAFT' | 'ACTIVE' | 'SUSPENDED' | 'CLOSED'
  dateDebut: string
  dateFin: string | null
  devise: string
  notes: string | null
  site: {
    id: number
    nom: string
  }
  createdAt: string
  updatedAt: string
}

export interface ContractFilters {
  siteId?: number
  statut?: string
  periodicite?: string
}

export interface ContractCreatePayload {
  siteId: number
  reference: string
  libelle: string
  periodicite: 'MONTHLY' | 'QUARTERLY' | 'SEMIANNUAL' | 'YEARLY'
  statut?: 'DRAFT' | 'ACTIVE' | 'SUSPENDED' | 'CLOSED'
  dateDebut: string
  dateFin?: string | null
  devise?: string
  notes?: string | null
}

export type ContractUpdatePayload = Partial<ContractCreatePayload>

export type ContractLineType = 'FORFAIT_MAINTENANCE' | 'IMPRIMANTE' | 'INTERVENTION' | 'AUTRE'

export interface ContractLineItem {
  id: number
  type: ContractLineType
  libelle: string
  quantite: string
  prixUnitaireHt: string
  coefficientIndexation: string | null
  dateDebut: string | null
  dateFin: string | null
  actif: boolean
  site: {
    id: number
    nom: string
  } | null
  imprimante: {
    id: number
    numeroSerie: string | null
    modele: string
  } | null
  meta: Record<string, unknown> | null
  createdAt: string
  updatedAt: string
}

export interface ContractLineCreatePayload {
  type: ContractLineType
  libelle: string
  quantite?: string
  prixUnitaireHt?: string
  coefficientIndexation?: string | null
  dateDebut?: string | null
  dateFin?: string | null
  actif?: boolean
  siteId?: number | null
  imprimanteId?: number | null
  meta?: Record<string, unknown> | null
}

export type ContractLineUpdatePayload = Partial<ContractLineCreatePayload>

export interface BillingPeriodItem {
  id: number
  contratId: number
  dateDebut: string
  dateFin: string
  statut: 'DRAFT' | 'READY' | 'LOCKED' | 'EXPORTED'
  totalHt: string
  lineCount: number
  generatedAt: string
  lockedAt: string | null
}

export interface BillingLineItem {
  id: number
  type: string
  description: string
  quantite: string
  tarifUnitaireHt: string | null
  coefficientIndexation: string | null
  prixUnitaireHt: string
  montantHt: string
  interventionId: number | null
  imprimanteId: number | null
  meta: Record<string, unknown> | null
  createdAt: string
}

export interface BillingPeriodDetail extends BillingPeriodItem {
  contrat: {
    id: number
    reference: string
    libelle: string
    site: {
      id: number
      nom: string
    }
  }
  lignes: BillingLineItem[]
}

export interface BillingPeriodGeneratePayload {
  dateDebut?: string
  dateFin?: string
  replaceExisting?: boolean
  interventionUnitPriceHt?: string
}

export async function fetchContracts(filters?: ContractFilters): Promise<ContractItem[]> {
  const sp = new URLSearchParams()
  if (filters?.siteId != null) sp.set('siteId', String(filters.siteId))
  if (filters?.statut) sp.set('statut', filters.statut)
  if (filters?.periodicite) sp.set('periodicite', filters.periodicite)
  const qs = sp.toString()
  const url = `${API_BASE}/contracts` + (qs ? `?${qs}` : '')
  const res = await apiFetch(url)
  const body = await res.json().catch(() => [])
  if (!res.ok) {
    const err = (body?.error as string) || 'Erreur chargement contrats'
    throw new Error(err)
  }
  return body
}

export async function createContract(data: ContractCreatePayload): Promise<ContractItem> {
  const res = await apiFetch(`${API_BASE}/contracts`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur creation contrat')
  }
  return body
}

export async function fetchContract(id: number): Promise<ContractItem> {
  const res = await apiFetch(`${API_BASE}/contracts/${id}`)
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur chargement contrat')
  }
  return body
}

export async function updateContract(id: number, data: ContractUpdatePayload): Promise<ContractItem> {
  const res = await apiFetch(`${API_BASE}/contracts/${id}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur mise a jour contrat')
  }
  return body
}

export async function deleteContract(id: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/contracts/${id}`, {
    method: 'DELETE',
  })
  if (!res.ok) {
    const body = await res.json().catch(() => ({}))
    throw new Error((body?.error as string) || 'Erreur suppression contrat')
  }
}

export async function fetchContractLines(contractId: number): Promise<ContractLineItem[]> {
  const res = await apiFetch(`${API_BASE}/contracts/${contractId}/lines`)
  const body = await res.json().catch(() => [])
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur chargement lignes contrat')
  }
  return body
}

export async function createContractLine(
  contractId: number,
  data: ContractLineCreatePayload
): Promise<ContractLineItem> {
  const res = await apiFetch(`${API_BASE}/contracts/${contractId}/lines`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur creation ligne contrat')
  }
  return body
}

export async function updateContractLine(
  contractId: number,
  lineId: number,
  data: ContractLineUpdatePayload
): Promise<ContractLineItem> {
  const res = await apiFetch(`${API_BASE}/contracts/${contractId}/lines/${lineId}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur mise a jour ligne contrat')
  }
  return body
}

export async function deleteContractLine(contractId: number, lineId: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/contracts/${contractId}/lines/${lineId}`, {
    method: 'DELETE',
  })
  if (!res.ok) {
    const body = await res.json().catch(() => ({}))
    throw new Error((body?.error as string) || 'Erreur suppression ligne contrat')
  }
}

export async function fetchBillingPeriods(contractId: number): Promise<BillingPeriodItem[]> {
  const res = await apiFetch(`${API_BASE}/contracts/${contractId}/billing-periods`)
  const body = await res.json().catch(() => [])
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur chargement periodes')
  }
  return body
}

export async function generateBillingPeriod(
  contractId: number,
  data: BillingPeriodGeneratePayload
): Promise<BillingPeriodDetail> {
  const res = await apiFetch(`${API_BASE}/contracts/${contractId}/billing-periods/generate`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur generation periode')
  }
  return body
}

export async function fetchBillingPeriodPreview(periodId: number): Promise<BillingPeriodDetail> {
  const res = await apiFetch(`${API_BASE}/billing-periods/${periodId}/preview`)
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur chargement preview periode')
  }
  return body
}

export async function lockBillingPeriod(periodId: number): Promise<BillingPeriodDetail> {
  const res = await apiFetch(`${API_BASE}/billing-periods/${periodId}/lock`, {
    method: 'POST',
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur verrouillage periode')
  }
  return body
}

export async function deleteBillingPeriod(periodId: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/billing-periods/${periodId}`, {
    method: 'DELETE',
  })
  if (!res.ok) {
    const body = await res.json().catch(() => ({}))
    throw new Error((body?.error as string) || 'Erreur suppression periode')
  }
}

export interface PieceAvecStocks {
  pieceId: number
  reference: string
  refBis?: string | null
  libelle: string
  type: string
  categorie?: string
  variant?: string | null
  nature?: string | null
  modeles?: ModeleItemSimple[]
  quantiteStockGeneral: number
  quantiteStockSite: number
  quantiteStockSiteAdminOnly?: number
}

export interface SiteDetail {
  id: number
  nom: string
  hasTAlert?: boolean
  createdAt: string
  imprimantes: Imprimante[]
  anciennesImprimantes?: Imprimante[]
  stocks: StockItem[]
  piecesAvecStocks: PieceAvecStocks[]
  contacts?: SiteContactLink[]
}

export interface SiteContactLink {
  linkId: number | null
  id: number
  displayName: string
  email: string | null
  emailAddresses?: ContactEmailAddress[]
  mobilePhone: string | null
  businessPhone: string | null
  phoneNumbers?: ContactPhoneNumber[]
  companyName: string | null
  jobTitle: string | null
  businessAddress?: ContactAddress | null
  homeAddress?: ContactAddress | null
  otherAddress?: ContactAddress | null
  contactNotes?: string | null
  role: string | null
  favorite: boolean
  notes: string | null
}

export interface SiteContactLinkPayload {
  contactId?: number
  role?: string | null
  favorite?: boolean
  notes?: string | null
}

export interface StockItem {
  id: number
  pieceId: number
  pieceReference: string
  pieceRefBis?: string | null
  pieceLibelle: string
  pieceType: string
  categorie?: string
  variant?: string | null
  nature?: string | null
  quantite: number
  scope?: string
  dateReference: string | null
  updatedAt: string
}

export interface StockMovementItem {
  id: number
  movementType: string
  stockScope: string
  quantityDelta: number
  quantityBefore: number
  quantityAfter: number
  reason: string
  commentaire: string | null
  createdAt: string
  piece: {
    id: number
    reference: string
    refBis: string | null
    libelle: string
    categorie: string
    variant?: string | null
    nature?: string | null
    modeles?: ModeleItemSimple[]
  }
  user: {
    id: number
    email: string | null
    firstName: string
    lastName: string
  }
  intervention: {
    id: number
    title: string
    statut: string
  } | null
}

export interface StockMovementCreatePayload {
  pieceId: number
  quantityDelta: number
  reason?: string
  commentaire?: string | null
  scope?: 'TECH_VISIBLE' | 'ADMIN_ONLY'
  interventionId?: number | null
}

export interface StockMovementSearchParams {
  limit?: number
  pieceId?: number
  movementType?: string
  reason?: string
  scope?: 'TECH_VISIBLE' | 'ADMIN_ONLY'
}

/** Vue globale des stocks : quantité site null + total sites client */
export interface StockGlobalItem {
  pieceId: number
  reference: string
  refBis?: string | null
  libelle: string
  type: string
  categorie?: string
  variant?: string | null
  nature?: string | null
  modeles?: ModeleItemSimple[]
  quantiteStockGeneral: number
  totalSitesClient: number
}

export interface ModeleItem {
  id: number
  nom: string
  constructeur: string
  reference?: string | null
}

export interface StockSearchParams {
  ref?: string
  refBis?: string
  categorie?: string
  modeleId?: number
  page?: number
  limit?: number
}

export interface PaginatedResponse<T> {
  data: T[]
  pagination: {
    page: number
    limit: number
    total: number
    totalPages: number
  }
}

export async function fetchModeles(): Promise<ModeleItem[]> {
  const res = await apiFetch(`${API_BASE}/modeles`)
  if (!res.ok) throw new Error('Erreur chargement des modèles')
  return res.json()
}

export interface ModeleDetail {
  id: number
  nom: string
  constructeur: string
  reference?: string | null
  pieces: Array<{ id: number; reference: string; libelle: string }>
  createdAt: string
}

export async function fetchModele(id: number): Promise<ModeleDetail> {
  const res = await apiFetch(`${API_BASE}/modeles/${id}`)
  if (!res.ok) throw new Error('Erreur chargement du modèle')
  return res.json()
}

export interface ModeleCreate {
  nom: string
  constructeur: string
  reference?: string | null
}

export interface ModeleUpdate {
  nom?: string
  constructeur?: string
  reference?: string | null
}

export async function createModele(data: ModeleCreate): Promise<ModeleDetail> {
  const res = await apiFetch(`${API_BASE}/modeles`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  if (!res.ok) {
    const resData = await res.json().catch(() => ({}))
    const err = (resData?.error as string) || (resData?.errors ? JSON.stringify(resData.errors) : 'Erreur création modèle')
    throw new Error(err)
  }
  return res.json()
}

export async function updateModele(id: number, data: ModeleUpdate): Promise<ModeleDetail> {
  const res = await apiFetch(`${API_BASE}/modeles/${id}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  if (!res.ok) {
    const resData = await res.json().catch(() => ({}))
    const err = (resData?.error as string) || (resData?.errors ? JSON.stringify(resData.errors) : 'Erreur modification modèle')
    throw new Error(err)
  }
  return res.json()
}

export async function fetchStocksGlobal(params?: StockSearchParams): Promise<PaginatedResponse<StockGlobalItem>> {
  const sp = new URLSearchParams()
  if (params?.ref) sp.set('ref', params.ref)
  if (params?.refBis) sp.set('refBis', params.refBis)
  if (params?.categorie) sp.set('categorie', params.categorie)
  if (params?.modeleId != null) sp.set('modeleId', String(params.modeleId))
  if (params?.page != null) sp.set('page', String(params.page))
  if (params?.limit != null) sp.set('limit', String(params.limit))
  const qs = sp.toString()
  const url = `${API_BASE}/stocks` + (qs ? `?${qs}` : '')
  const res = await apiFetch(url)
  if (!res.ok) throw new Error('Erreur chargement des stocks')
  return res.json()
}

export async function fetchSiteDetail(id: number, params?: StockSearchParams): Promise<SiteDetail> {
  const sp = new URLSearchParams()
  if (params?.ref) sp.set('ref', params.ref)
  if (params?.refBis) sp.set('refBis', params.refBis)
  if (params?.categorie) sp.set('categorie', params.categorie)
  if (params?.modeleId != null) sp.set('modeleId', String(params.modeleId))
  const qs = sp.toString()
  const url = `${API_BASE}/sites/${id}/detail` + (qs ? `?${qs}` : '')
  const res = await apiFetch(url)
  const data = await res.json().catch(() => ({}))
  if (!res.ok) {
    const msg = (data?.error as string) || `Erreur ${res.status}`
    throw new Error(msg)
  }
  return data
}

export async function addSiteContact(siteId: number, data: SiteContactLinkPayload & { contactId: number }): Promise<SiteContactLink> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/contacts`, {
    method: 'POST',
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur liaison contact')
  }

  return body as SiteContactLink
}

export async function updateSiteContact(
  siteId: number,
  contactId: number,
  data: Omit<SiteContactLinkPayload, 'contactId'>
): Promise<SiteContactLink> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/contacts/${contactId}`, {
    method: 'PATCH',
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur modification liaison contact')
  }

  return body as SiteContactLink
}

export async function removeSiteContact(siteId: number, contactId: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/contacts/${contactId}`, {
    method: 'DELETE',
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur suppression liaison contact')
  }
}

export interface SiteNotscanItem {
  id: number
  address: string
  notes: string | null
  isActive: boolean
  createdAt: string
  updatedAt: string
}

export interface SiteCredentialItem {
  id: number
  label: string
  username: string | null
  notes: string | null
  hasSecret: boolean
  secretMasked: string
  createdAt: string
  updatedAt: string
}

export interface SiteNoteItem {
  id: number
  content: string
  authorName: string | null
  createdAt: string
  updatedAt: string
}

export interface SiteFileItem {
  id: number
  label: string
  originalName: string
  category: 'ADDRESS_BOOK' | 'CONFIG' | 'OTHER'
  mimeType: string | null
  extension: string | null
  sizeBytes: number
  downloadUrl: string | null
  contentUrl: string | null
  createdAt: string
  updatedAt: string
}

export interface SiteFileContent {
  encoding: 'utf-8' | 'base64'
  editable: boolean
  truncated: boolean
  content: string
}

export interface SiteResources {
  siteId: number
  hasNotscan: boolean
  activeNotscanCount: number
  notscans: SiteNotscanItem[]
  credentials: SiteCredentialItem[]
  notes: SiteNoteItem[]
  files: SiteFileItem[]
}

export async function fetchSiteResources(siteId: number): Promise<SiteResources> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/resources`)
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur chargement ressources site')
  }
  return body
}

export async function createSiteNotscan(
  siteId: number,
  data: { address: string; notes?: string | null; isActive?: boolean }
): Promise<SiteNotscanItem> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/notscans`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((body?.error as string) || 'Erreur creation NOTscan')
  return body
}

export async function updateSiteNotscan(
  siteId: number,
  notscanId: number,
  data: Partial<{ address: string; notes: string | null; isActive: boolean }>
): Promise<SiteNotscanItem> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/notscans/${notscanId}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((body?.error as string) || 'Erreur mise a jour NOTscan')
  return body
}

export async function deleteSiteNotscan(siteId: number, notscanId: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/notscans/${notscanId}`, {
    method: 'DELETE',
  })
  if (!res.ok) {
    const body = await res.json().catch(() => ({}))
    throw new Error((body?.error as string) || 'Erreur suppression NOTscan')
  }
}

export async function createSiteCredential(
  siteId: number,
  data: { label: string; username?: string | null; secret: string; notes?: string | null }
): Promise<SiteCredentialItem> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/credentials`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((body?.error as string) || 'Erreur creation identifiant')
  return body
}

export async function updateSiteCredential(
  siteId: number,
  credentialId: number,
  data: Partial<{ label: string; username: string | null; secret: string; notes: string | null }>
): Promise<SiteCredentialItem> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/credentials/${credentialId}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((body?.error as string) || 'Erreur mise a jour identifiant')
  return body
}

export async function deleteSiteCredential(siteId: number, credentialId: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/credentials/${credentialId}`, {
    method: 'DELETE',
  })
  if (!res.ok) {
    const body = await res.json().catch(() => ({}))
    throw new Error((body?.error as string) || 'Erreur suppression identifiant')
  }
}

export async function revealSiteCredentialSecret(siteId: number, credentialId: number): Promise<string> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/credentials/${credentialId}/secret`)
  const body = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((body?.error as string) || 'Erreur lecture secret')
  return String(body?.secret ?? '')
}

export async function createSiteNote(siteId: number, content: string): Promise<SiteNoteItem> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/notes`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ content }),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((body?.error as string) || 'Erreur creation note')
  return body
}

export async function updateSiteNote(siteId: number, noteId: number, content: string): Promise<SiteNoteItem> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/notes/${noteId}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ content }),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((body?.error as string) || 'Erreur mise a jour note')
  return body
}

export async function deleteSiteNote(siteId: number, noteId: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/notes/${noteId}`, {
    method: 'DELETE',
  })
  if (!res.ok) {
    const body = await res.json().catch(() => ({}))
    throw new Error((body?.error as string) || 'Erreur suppression note')
  }
}

export async function createSiteFile(
  siteId: number,
  data: { file: File; label?: string; category?: 'ADDRESS_BOOK' | 'CONFIG' | 'OTHER' }
): Promise<SiteFileItem> {
  const formData = new FormData()
  formData.append('file', data.file)
  if (data.label) formData.append('label', data.label)
  if (data.category) formData.append('category', data.category)

  const res = await apiFetch(`${API_BASE}/sites/${siteId}/files`, {
    method: 'POST',
    body: formData,
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((body?.error as string) || 'Erreur upload fichier')
  return body
}

export async function updateSiteFile(
  siteId: number,
  fileId: number,
  data: {
    label?: string
    category?: 'ADDRESS_BOOK' | 'CONFIG' | 'OTHER'
    replacementFile?: File
    content?: string
  }
): Promise<SiteFileItem> {
  let response: Response

  if (data.replacementFile) {
    const formData = new FormData()
    formData.append('file', data.replacementFile)
    if (data.label != null) formData.append('label', data.label)
    if (data.category != null) formData.append('category', data.category)
    response = await apiFetch(`${API_BASE}/sites/${siteId}/files/${fileId}`, {
      method: 'PATCH',
      body: formData,
    })
  } else {
    response = await apiFetch(`${API_BASE}/sites/${siteId}/files/${fileId}`, {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        label: data.label,
        category: data.category,
        content: data.content,
      }),
    })
  }

  const body = await response.json().catch(() => ({}))
  if (!response.ok) throw new Error((body?.error as string) || 'Erreur mise a jour fichier')
  return body
}

export async function deleteSiteFile(siteId: number, fileId: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/files/${fileId}`, {
    method: 'DELETE',
  })
  if (!res.ok) {
    const body = await res.json().catch(() => ({}))
    throw new Error((body?.error as string) || 'Erreur suppression fichier')
  }
}

export async function fetchSiteFileContent(siteId: number, fileId: number): Promise<SiteFileContent> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/files/${fileId}/content`)
  const body = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((body?.error as string) || 'Erreur lecture fichier')
  return body
}

export async function downloadSiteFile(siteId: number, fileId: number, fallbackFileName: string): Promise<void> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/files/${fileId}/download`)
  await saveSiteDownload(res, fallbackFileName, 'Erreur telechargement fichier')
}

export async function downloadSitePrinterReport(siteId: number, printerId: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/imprimantes/${printerId}/rapport.pdf`)
  await saveSiteDownload(res, `rapport-imprimante-${printerId}.pdf`, 'Impossible de télécharger le rapport de l’imprimante.')
}

async function saveSiteDownload(res: Response, fallbackFileName: string, errorMessage: string): Promise<void> {
  if (!res.ok) {
    const body = await res.json().catch(() => ({}))
    throw new Error((body?.error as string) || errorMessage)
  }

  const blob = await res.blob()
  const disposition = res.headers.get('Content-Disposition') || ''
  const filenameMatch = disposition.match(/filename="?([^"]+)"?/i)
  const fileName = filenameMatch?.[1] || fallbackFileName

  const url = URL.createObjectURL(blob)
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = fileName
  document.body.appendChild(anchor)
  anchor.click()
  anchor.remove()
  URL.revokeObjectURL(url)
}

export async function fetchSiteStockMovements(
  siteId: number,
  params?: StockMovementSearchParams
): Promise<StockMovementItem[]> {
  const sp = new URLSearchParams()
  if (params?.limit != null) sp.set('limit', String(params.limit))
  if (params?.pieceId != null) sp.set('pieceId', String(params.pieceId))
  if (params?.movementType) sp.set('movementType', params.movementType)
  if (params?.reason) sp.set('reason', params.reason)
  if (params?.scope) sp.set('scope', params.scope)
  const qs = sp.toString()
  const url = `${API_BASE}/sites/${siteId}/stock-movements` + (qs ? `?${qs}` : '')
  const res = await apiFetch(url)
  if (!res.ok) throw new Error('Erreur chargement des mouvements de stock')
  return res.json()
}

export async function createSiteStockMovement(
  siteId: number,
  data: StockMovementCreatePayload
): Promise<{ movement: StockMovementItem; stock: StockItem }> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/stock-movements`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur creation mouvement de stock')
  }
  return body
}

export async function updatePieceRefBis(pieceId: number, refBis: string | null): Promise<{ refBis: string | null }> {
  const res = await apiFetch(`${API_BASE}/pieces/${pieceId}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ refBis: refBis ?? '' }),
  })
  if (!res.ok) throw new Error('Erreur mise à jour ref-bis')
  return res.json()
}

export interface PieceUpdate {
  reference?: string
  libelle?: string
  refBis?: string | null
  variant?: string | null
  nature?: string | null
  categorie?: string
  modeleIds?: number[]
}

export interface PieceCreate {
  reference: string
  libelle: string
  refBis?: string | null
  categorie: string
  variant?: string | null
  nature?: string | null
  modeleIds?: number[]
}

export async function createPiece(data: PieceCreate): Promise<PieceItem> {
  const res = await apiFetch(`${API_BASE}/pieces`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    const err = (body?.error as string) || (body?.errors ? JSON.stringify(body.errors) : 'Erreur creation piece')
    throw new Error(err)
  }
  return body
}

export async function updatePiece(pieceId: number, update: PieceUpdate): Promise<PieceItem> {
  const res = await apiFetch(`${API_BASE}/pieces/${pieceId}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(update),
  })
  if (!res.ok) {
    const data = await res.json().catch(() => ({}))
    const err = (data?.error as string) || (data?.errors ? JSON.stringify(data.errors) : 'Erreur mise à jour pièce')
    throw new Error(err)
  }
  return res.json()
}

export async function deletePiece(pieceId: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/pieces/${pieceId}`, {
    method: 'DELETE',
  })
  if (!res.ok) {
    const data = await res.json().catch(() => ({}))
    const err = (data?.error as string) || 'Erreur suppression pièce'
    throw new Error(err)
  }
}

export async function addModeleToPiece(pieceId: number, modeleId: number): Promise<PieceItem> {
  const res = await apiFetch(`${API_BASE}/pieces/${pieceId}/modeles`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ modeleId }),
  })
  if (!res.ok) throw new Error('Erreur ajout modèle')
  return res.json()
}

export async function removeModeleFromPiece(pieceId: number, modeleId: number): Promise<PieceItem> {
  const res = await apiFetch(`${API_BASE}/pieces/${pieceId}/modeles/${modeleId}`, {
    method: 'DELETE',
  })
  if (!res.ok) throw new Error('Erreur suppression modèle')
  return res.json()
}

export async function upsertStock(
  siteId: number,
  pieceId: number,
  quantite: number,
  scope?: 'TECH_VISIBLE' | 'ADMIN_ONLY'
): Promise<StockItem> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/stocks`, {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ pieceId, quantite, scope }),
  })
  if (!res.ok) throw new Error('Erreur mise à jour du stock')
  return res.json()
}

export async function updateSiteStockInventory(
  siteId: number,
  items: { pieceId: number; quantite: number }[],
): Promise<StockItem[]> {
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/stocks`, {
    method: 'PUT',
    body: JSON.stringify({ items }),
  })
  return operationNotificationJson(res, 'Impossible d’enregistrer les quantités du stock.')
}

export async function upsertStockGeneral(pieceId: number, quantite: number): Promise<StockItem> {
  const res = await apiFetch(`${API_BASE}/stocks/general`, {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ pieceId, quantite }),
  })
  if (!res.ok) throw new Error('Erreur mise à jour du stock général')
  return res.json()
}

export async function deleteStockGeneral(pieceId: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/stocks/general/${pieceId}`, {
    method: 'DELETE',
  })
  if (!res.ok) {
    const data = await res.json().catch(() => ({}))
    const err = (data?.error as string) || 'Erreur suppression stock général'
    throw new Error(err)
  }
}

export async function deleteStock(
  siteId: number,
  pieceId: number,
  scope?: 'TECH_VISIBLE' | 'ADMIN_ONLY'
): Promise<void> {
  const qs = scope ? `?scope=${encodeURIComponent(scope)}` : ''
  const res = await apiFetch(`${API_BASE}/sites/${siteId}/stocks/${pieceId}${qs}`, {
    method: 'DELETE',
  })
  if (!res.ok) {
    const data = await res.json().catch(() => ({}))
    const err = (data?.error as string) || 'Erreur suppression stock'
    throw new Error(err)
  }
}

export interface ModeleItemSimple {
  id: number
  nom: string
  constructeur: string
}

export interface PieceItem {
  id: number
  reference: string
  refBis?: string | null
  libelle: string
  categorie: string
  variant?: string | null
  nature?: string | null
  modeles?: ModeleItemSimple[]
}

export async function fetchPieces(params?: { q?: string; limit?: number }): Promise<PieceItem[]> {
  const sp = new URLSearchParams()
  if (params?.q) sp.set('q', params.q)
  if (params?.limit != null) sp.set('limit', String(params.limit))
  const qs = sp.toString()
  const url = `${API_BASE}/pieces` + (qs ? `?${qs}` : '')
  const res = await apiFetch(url)
  if (!res.ok) throw new Error('Erreur chargement des pieces')
  return res.json()
}

export async function fetchPiecesByModele(modeleId: number): Promise<PieceItem[]> {
  const res = await apiFetch(`${API_BASE}/modeles/${modeleId}/pieces`)
  if (!res.ok) throw new Error('Erreur chargement des pièces')
  return res.json()
}

export interface ImprimanteCreate {
  siteId: number
  modeleId?: number
  modele?: string
  emplacement: string
  numeroSerie?: string | null
  constructeur?: string
  ipAddress?: string | null
  color?: boolean
  gerer?: boolean
}

export async function createImprimante(payload: ImprimanteCreate): Promise<Imprimante> {
  const res = await apiFetch(`${API_BASE}/imprimantes`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })
  const data = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error((data?.error as string) || 'Erreur lors de la création de l’imprimante')
  return data as Imprimante
}

export async function fetchImprimantes(siteId?: number, opts?: { includeInactive?: boolean }): Promise<Imprimante[]> {
  const params = new URLSearchParams()
  if (siteId != null) params.set('siteId', String(siteId))
  if (opts?.includeInactive) params.set('includeInactive', '1')
  const qs = params.toString()
  const url = `${API_BASE}/imprimantes${qs ? `?${qs}` : ''}`
  const res = await apiFetch(url)
  if (!res.ok) throw new Error('Erreur chargement des imprimantes')
  return res.json()
}

export async function fetchImprimante(id: number): Promise<Imprimante> {
  const res = await apiFetch(`${API_BASE}/imprimantes/${id}`)
  if (!res.ok) throw new Error('Imprimante non trouvée')
  return res.json()
}

export async function updateImprimante(
  id: number,
  update: { siteId?: number | null; emplacement?: string | null; gerer?: boolean; ipAddress?: string | null }
): Promise<Imprimante> {
  const res = await apiFetch(`${API_BASE}/imprimantes/${id}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(update),
  })
  if (!res.ok) {
    const data = await res.json().catch(() => ({}))
    throw new Error((data?.error as string) || 'Erreur mise a jour imprimante')
  }
  return res.json()
}

export async function fetchPrinterAssignments(imprimanteId: number): Promise<PrinterAssignment[]> {
  const res = await apiFetch(`${API_BASE}/imprimantes/${imprimanteId}/assignments`)
  if (!res.ok) throw new Error('Erreur chargement historique affectations')
  return res.json()
}

export async function reinstallImprimante(
  id: number,
  payload: { siteId: number; effectiveAt?: string | null; notes?: string | null }
): Promise<{ imprimante: Imprimante; assignment: PrinterAssignment }> {
  const res = await apiFetch(`${API_BASE}/imprimantes/${id}/reinstall`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  })
  if (!res.ok) {
    const data = await res.json().catch(() => ({}))
    throw new Error((data?.error as string) || 'Erreur reinstallation imprimante')
  }
  return res.json()
}

export interface RapportsPage {
  items: RapportImprimante[]
  total: number
  page: number
  limit: number
  totalPages: number
}

export async function fetchRapports(
  imprimanteId: number,
  opts?: { page?: number; limit?: number }
): Promise<RapportsPage> {
  const params = new URLSearchParams()
  params.set('page', String(opts?.page ?? 1))
  params.set('limit', String(opts?.limit ?? 10))
  const url = `${API_BASE}/imprimantes/${imprimanteId}/rapports?${params}`
  const res = await apiFetch(url)
  if (!res.ok) throw new Error('Erreur chargement des rapports')
  const data = await res.json()
  // Compatibilité : si l'API renvoie un tableau direct (ancien format)
  if (Array.isArray(data)) {
    return { items: data, total: data.length, page: 1, limit: data.length, totalPages: 1 }
  }
  return data
}

export async function fetchTonerReplacements(
  imprimanteId: number,
  opts?: { limit?: number }
): Promise<TonerReplacementEvent[]> {
  const params = new URLSearchParams()
  params.set('limit', String(opts?.limit ?? 50))
  const url = `${API_BASE}/imprimantes/${imprimanteId}/toner-replacements?${params}`
  const res = await apiFetch(url)
  if (!res.ok) throw new Error('Erreur chargement des remplacements toner')
  return res.json()
}

export async function fetchTonerAnalytics(days?: number): Promise<TonerAnalyticsPayload> {
  const params = new URLSearchParams()
  if (days != null) params.set('days', String(days))
  const qs = params.toString()
  const url = `${API_BASE}/analytics/toner` + (qs ? `?${qs}` : '')
  const res = await apiFetch(url)
  if (!res.ok) throw new Error('Erreur chargement des analyses toner')
  return res.json()
}

export interface AlertesQuery {
  numeroSerie?: string
  siteId?: number
  includeInactive?: boolean
  onlyActionable?: boolean
  limit?: number
  offset?: number
}

export async function fetchAlertes(numeroSerieOrQuery?: string | AlertesQuery): Promise<Alerte[]> {
  const query: AlertesQuery =
    typeof numeroSerieOrQuery === 'string'
      ? { numeroSerie: numeroSerieOrQuery }
      : (numeroSerieOrQuery ?? {})

  const sp = new URLSearchParams()
  if (query.numeroSerie) sp.set('numeroSerie', query.numeroSerie)
  if (query.siteId != null) sp.set('siteId', String(query.siteId))
  if (query.includeInactive) sp.set('includeInactive', 'true')
  if (query.onlyActionable) sp.set('onlyActionable', 'true')
  if (query.limit != null) sp.set('limit', String(query.limit))
  if (query.offset != null) sp.set('offset', String(query.offset))

  const qs = sp.toString()
  const url = `${API_BASE}/alertes` + (qs ? `?${qs}` : '')
  const res = await apiFetch(url)
  if (!res.ok) throw new Error('Erreur chargement des alertes')
  return res.json()
}

export async function updateAlerteActive(id: number, active: boolean): Promise<Alerte> {
  const res = await apiFetch(`${API_BASE}/alertes/${id}/active`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ active }),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur mise a jour alerte')
  }
  return body
}

export async function syncAlertesWithStocks(): Promise<{ resolved: number; created: number }> {
  const res = await apiFetch(`${API_BASE}/alertes/sync-stocks`, { method: 'POST' })
  if (!res.ok) {
    const body = await res.json().catch(() => ({}))
    throw new Error((body?.error as string) || 'La synchronisation des alertes a échoué.')
  }
  return res.json()
}

export async function fetchAlertRuleConfig(): Promise<AlertRuleConfig> {
  const res = await apiFetch(`${API_BASE}/alert-rule-config`)
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur chargement reglage alertes')
  }
  return body
}

export async function updateAlertRuleConfig(config: {
  mode: AlertRuleMode
  minPrinters: number
  simpleStatusOnly: boolean
  thresholds: AlertRuleThreshold[]
}): Promise<AlertRuleConfig> {
  const res = await apiFetch(`${API_BASE}/alert-rule-config`, {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(config),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur mise a jour reglage alertes')
  }
  return body
}

export async function simulateAlertRule(data: {
  levels: number[]
  stockQuantity: number
  thresholds: AlertRuleThreshold[]
}): Promise<AlertRuleSimulation> {
  const res = await apiFetch(`${API_BASE}/alert-rule-config/simulate`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur simulation reglage alertes')
  }
  return body
}

export async function deleteAlerte(id: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/alertes/${id}`, {
    method: 'DELETE',
  })
  if (!res.ok) {
    const body = await res.json().catch(() => ({}))
    throw new Error((body?.error as string) || 'Erreur suppression alerte')
  }
}

export async function fetchItems(): Promise<Item[]> {
  const res = await apiFetch(`${API_BASE}/items`)
  if (!res.ok) throw new Error('Erreur chargement des items')
  return res.json()
}

export async function fetchItem(id: number): Promise<Item> {
  const res = await apiFetch(`${API_BASE}/items/${id}`)
  if (!res.ok) throw new Error('Item non trouvé')
  return res.json()
}

export async function createItem(data: { title: string; description?: string | null }): Promise<Item> {
  const res = await apiFetch(`${API_BASE}/items`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  if (!res.ok) throw new Error('Erreur création')
  return res.json()
}

export async function updateItem(id: number, data: Partial<Pick<Item, 'title' | 'description'>>): Promise<Item> {
  const res = await apiFetch(`${API_BASE}/items/${id}`, {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  })
  if (!res.ok) throw new Error('Erreur mise à jour')
  return res.json()
}

export async function deleteItem(id: number): Promise<void> {
  const res = await apiFetch(`${API_BASE}/items/${id}`, { method: 'DELETE' })
  if (!res.ok) throw new Error('Erreur suppression')
}

// --- Admin : anomalies d'import CSV (CSV Alert) ---

export type CsvAnomalyStatus = 'OPEN' | 'RESOLVED' | 'IGNORED'

export type CsvAnomalyAction =
  | 'IGNORE'
  | 'RESOLVE'
  | 'REOPEN'
  | 'KEEP_CURRENT_SITE'
  | 'ASSIGN_TO_INCOMING_SITE'
  | 'ASSIGN_TO_SITE'
  | 'REVERT_MOVE'
  | 'RETRY_IMPORT'

export interface CsvAnomalySiteRef {
  id: number | null
  nom: string
}

export interface CsvAnomaly {
  id: number
  type: string
  status: CsvAnomalyStatus
  serialNumber: string
  message: string | null
  imprimante: {
    id: number | null
    numeroSerie: string
    modeleNom: string
    site: CsvAnomalySiteRef | null
  } | null
  currentSite: CsvAnomalySiteRef | null
  incomingSite: CsvAnomalySiteRef | null
  incomingSiteName: string | null
  payload: {
    row?: Record<string, unknown>
    rowsCount?: number
    error?: string
    [key: string]: unknown
  }
  occurrences: number
  createdAt: string
  lastSeenAt: string | null
  resolvedAt: string | null
  resolutionAction: string | null
  resolutionNote: string | null
  resolvedBy: { id: number | null; name: string } | null
  availableActions: CsvAnomalyAction[]
}

export interface CsvAnomalyList {
  items: CsvAnomaly[]
  total: number
  countsByType: Record<string, number>
  countsByStatus: Record<string, number>
}

export interface CsvAnomalySummary {
  open: number
  lastSeenAt: string | null
}

export async function fetchCsvAnomalySummary(): Promise<CsvAnomalySummary> {
  const res = await apiFetch(`${API_BASE}/admin/csv-anomalies/summary`)
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur chargement CSV Alert')
  }
  return body
}

export async function fetchCsvAnomalies(params: {
  status?: CsvAnomalyStatus | 'ALL'
  type?: string
  q?: string
  limit?: number
  offset?: number
}): Promise<CsvAnomalyList> {
  const query = new URLSearchParams()
  if (params.status) query.set('status', params.status)
  if (params.type) query.set('type', params.type)
  if (params.q) query.set('q', params.q)
  if (params.limit) query.set('limit', String(params.limit))
  if (params.offset) query.set('offset', String(params.offset))
  const res = await apiFetch(`${API_BASE}/admin/csv-anomalies?${query.toString()}`)
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur chargement des anomalies CSV')
  }
  return body
}

export async function applyCsvAnomalyAction(
  id: number,
  payload: { action: CsvAnomalyAction; siteId?: number; note?: string },
): Promise<{ anomaly: CsvAnomaly; importResult: Record<string, unknown> | null }> {
  const res = await apiFetch(`${API_BASE}/admin/csv-anomalies/${id}/actions`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    throw new Error((body?.error as string) || 'Erreur traitement de l\'anomalie')
  }
  return body
}
