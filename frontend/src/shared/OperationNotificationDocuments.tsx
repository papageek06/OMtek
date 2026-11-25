import { useEffect, useState } from 'react'
import {
  downloadOperationNotificationPdf,
  fetchOperationNotifications,
  retryOperationNotification,
  type OperationNotification,
} from '../api/client'
import { useAuth } from '../context/AuthContext'
import { isAdmin } from './auth/permissions'
import './OperationNotificationDocuments.css'

const documentLabels: Record<OperationNotification['type'], string> = {
  intervention: 'Compte rendu d’intervention',
  stock: 'Mise à jour du stock',
  delivery: 'Livraison',
}

const documentDate = new Intl.DateTimeFormat('fr-FR', { dateStyle: 'short', timeStyle: 'short' })

interface Props {
  scope: 'sites' | 'interventions'
  id: number
}

export default function OperationNotificationDocuments({ scope, id }: Props) {
  const { user } = useAuth()
  const canRetry = isAdmin(user)
  const [documents, setDocuments] = useState<OperationNotification[] | null>(null)
  const [openingPdf, setOpeningPdf] = useState(false)
  const [retrying, setRetrying] = useState<number | null>(null)
  const [error, setError] = useState('')

  useEffect(() => {
    const controller = new AbortController()
    fetchOperationNotifications(scope, id, controller.signal)
      .then(setDocuments)
      .catch((err: Error) => {
        if (!controller.signal.aborted) setError(err.message)
      })
    return () => controller.abort()
  }, [id, scope])

  async function openPdf(item: OperationNotification, preview: boolean) {
    setError('')
    const tab = preview ? window.open('about:blank', '_blank') : null
    if (preview && !tab) {
      setError('Le navigateur a bloqué l’ouverture du PDF. Vous pouvez le télécharger.')
      return
    }
    if (tab) tab.opener = null
    setOpeningPdf(true)
    try {
      const pdf = await downloadOperationNotificationPdf(item.id)
      const url = URL.createObjectURL(pdf)
      if (tab) {
        tab.location.replace(url)
      } else {
        const link = document.createElement('a')
        link.href = url
        link.download = `${item.type}-${item.id}.pdf`
        document.body.appendChild(link)
        link.click()
        link.remove()
      }
      window.setTimeout(() => URL.revokeObjectURL(url), 60_000)
    } catch (err) {
      tab?.close()
      setError(err instanceof Error ? err.message : 'Impossible d’ouvrir le PDF.')
    } finally {
      setOpeningPdf(false)
    }
  }

  async function retry(id: number) {
    setRetrying(id)
    setError('')
    try {
      const updated = await retryOperationNotification(id)
      setDocuments((current) => current?.map((item) => item.id === id ? updated : item) ?? null)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Impossible de relancer l’envoi.')
    } finally {
      setRetrying(null)
    }
  }

  return (
    <section className="operation-documents" aria-label="Documents PDF">
      <h3>Documents PDF</h3>
      {error && <p role="alert">{error}</p>}
      {documents === null && !error && <p role="status">Chargement des documents…</p>}
      {documents?.length === 0 && <p>Aucun PDF disponible.</p>}
      {documents && documents.length > 0 && (
        <ul>
          {documents.map((item) => {
            const label = documentLabels[item.type]
            const date = documentDate.format(new Date(item.createdAt))
            const showRetry = canRetry && ['failed', 'unconfigured', 'pending'].includes(item.status)
            return (
              <li key={item.id}>
                <span>
                  {label}
                  <time dateTime={item.createdAt}>{date}</time>
                  {canRetry && item.status === 'failed' && <small>Échec de l’envoi</small>}
                  {canRetry && item.status === 'unconfigured' && <small>Destinataire non configuré</small>}
                </span>
                <div className="operation-documents__actions">
                  <button
                    type="button"
                    aria-label={`Consulter ${label}, ${date} dans un nouvel onglet`}
                    disabled={openingPdf}
                    onClick={() => void openPdf(item, true)}
                  >
                    Consulter
                  </button>
                  <button
                    type="button"
                    aria-label={`Télécharger ${label}, ${date}`}
                    disabled={openingPdf}
                    onClick={() => void openPdf(item, false)}
                  >
                    Télécharger
                  </button>
                  {showRetry && (
                    <button type="button" disabled={retrying !== null} onClick={() => void retry(item.id)}>
                      {retrying === item.id ? 'Envoi…' : 'Relancer l’envoi'}
                    </button>
                  )}
                </div>
              </li>
            )
          })}
        </ul>
      )}
    </section>
  )
}
