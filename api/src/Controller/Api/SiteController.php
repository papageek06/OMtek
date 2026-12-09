<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Alerte;
use App\Entity\Enum\NaturePiece;
use App\Entity\Enum\StockScope;
use App\Entity\Contact;
use App\Entity\Imprimante;
use App\Entity\Piece;
use App\Entity\RapportImprimante;
use App\Entity\Site;
use App\Entity\SiteContact;
use App\Entity\Stock;
use App\Entity\User;
use App\Service\SiteDeletionService;
use App\Service\PrinterReportPdf;
use App\Service\PrinterSerialConflictService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/sites', name: 'api_sites_')]
class SiteController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SiteDeletionService $siteDeletion,
        private readonly LoggerInterface $logger,
        private readonly PrinterSerialConflictService $serialConflicts,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $criteria = $this->isAdmin() ? [] : ['isHidden' => false];
        $sites = $this->em->getRepository(Site::class)->findBy($criteria, ['nom' => 'ASC']);
        $siteIds = array_values(array_filter(array_map(
            static fn (Site $site): ?int => $site->getId(),
            $sites
        ), static fn (?int $id): bool => $id !== null));
        $sitesWithTAlert = $this->findSitesWithActiveTAlert($siteIds);

        $data = array_map(function (Site $site) use ($sitesWithTAlert): array {
            $siteId = $site->getId();
            return [
                'id' => $siteId,
                'nom' => $site->getNom(),
                'isHidden' => $site->isHidden(),
                'hasTAlert' => $siteId !== null ? ($sitesWithTAlert[$siteId] ?? false) : false,
                'createdAt' => $site->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }, $sites);

        return new JsonResponse($data, Response::HTTP_OK);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        if (!$this->canManageSites()) {
            return $this->json(['error' => 'Accès refusé.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $nom = is_string($data['nom'] ?? null) ? trim($data['nom']) : '';
        if ($nom === '' || mb_strlen($nom) > 255) {
            return $this->json(['error' => 'Saisissez un nom de site de 1 à 255 caractères.'], Response::HTTP_BAD_REQUEST);
        }

        $site = (new Site())->setNom($nom);
        try {
            $this->em->persist($site);
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            return $this->json(['error' => 'Un site porte déjà ce nom.'], Response::HTTP_CONFLICT);
        }

        return $this->json(['id' => $site->getId()], Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): JsonResponse|Response
    {
        $site = $this->em->getRepository(Site::class)->find($id);
        if (!$site) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canAccessSite($site)) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }
        return new JsonResponse([
            'id' => $site->getId(),
            'nom' => $site->getNom(),
            'isHidden' => $site->isHidden(),
            'hasTAlert' => $site->getId() !== null ? $this->hasActiveTAlertOnSite($site->getId()) : false,
            'createdAt' => $site->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ], Response::HTTP_OK);
    }

    #[Route('/{id<\d+>}/imprimantes/{printerId<\d+>}/rapport.pdf', name: 'printer_report_pdf', methods: ['GET'])]
    public function printerReportPdf(int $id, int $printerId, PrinterReportPdf $pdf): Response
    {
        $site = $this->em->find(Site::class, $id);
        if (!$site || !$this->canAccessSite($site)) {
            return $this->json(['error' => 'Site introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $printer = $this->em->getRepository(Imprimante::class)->findOneBy(['id' => $printerId, 'site' => $site]);
        if (!$printer) {
            return $this->json(['error' => 'Imprimante introuvable sur ce site.'], Response::HTTP_NOT_FOUND);
        }

        $report = $this->em->getRepository(RapportImprimante::class)->createQueryBuilder('rapport')
            ->addSelect('COALESCE(rapport.lastScanDate, rapport.dateScan) AS HIDDEN effectiveScanDate')
            ->where('rapport.imprimante = :printer')
            ->andWhere('(rapport.siteSnapshot IS NULL OR rapport.siteSnapshot = :site)')
            ->setParameter('printer', $printer)
            ->setParameter('site', $site)
            ->orderBy('effectiveScanDate', 'DESC')
            ->addOrderBy('rapport.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        $response = new Response($pdf->render($site, $printer, $report), headers: [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
        ]);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            sprintf('rapport-imprimante-%d.pdf', $printerId),
        ));

        return $response;
    }

    #[Route('/{id}/detail', name: 'detail', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function detail(int $id, Request $request): JsonResponse|Response
    {
        try {
            $site = $this->em->getRepository(Site::class)->find($id);
            if (!$site) {
                return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
            }
            if (!$this->canAccessSite($site)) {
                return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
            }

            $allImprimantes = $this->em->getRepository(Imprimante::class)->findBy(
                ['site' => $site],
                ['numeroSerie' => 'ASC']
            );
            $imprimantes = array_values(array_filter(
                $allImprimantes,
                static fn (Imprimante $imprimante): bool => $imprimante->isGerer()
            ));
            $anciennesImprimantes = array_values(array_filter(
                $allImprimantes,
                static fn (Imprimante $imprimante): bool => !$imprimante->isGerer()
            ));
            $latestRapportsByImprimanteId = $this->findLatestRapportsByImprimante($allImprimantes);
            $conflictSitesByPrinter = $this->serialConflicts->findForPrinters($allImprimantes, $this->isAdmin());

            $imprimantesData = [];
            foreach ($imprimantes as $imp) {
                $imprimanteId = $imp->getId();
                $lastRapport = $imprimanteId !== null ? ($latestRapportsByImprimanteId[$imprimanteId] ?? null) : null;
                $imprimantesData[] = $this->imprimanteToArray($imp, $lastRapport, $conflictSitesByPrinter[$imprimanteId] ?? []);
            }
            $anciennesImprimantesData = [];
            foreach ($anciennesImprimantes as $imp) {
                $imprimanteId = $imp->getId();
                $lastRapport = $imprimanteId !== null ? ($latestRapportsByImprimanteId[$imprimanteId] ?? null) : null;
                $anciennesImprimantesData[] = $this->imprimanteToArray($imp, $lastRapport);
            }

            $stocks = $this->em->getRepository(Stock::class)->findBy(
                $this->buildStockCriteriaForSite($site),
                ['id' => 'ASC']
            );
            $stocksData = [];
            foreach ($stocks as $s) {
                $p = $s->getPiece();
                if (!$p) {
                    continue;
                }
                $stocksData[] = [
                    'id' => $s->getId(),
                    'pieceId' => $p->getId(),
                    'pieceReference' => $p->getReference(),
                    'pieceRefBis' => $p->getRefBis(),
                    'pieceLibelle' => $p->getLibelle(),
                    'pieceType' => $p->getTypeDisplay(),
                    'categorie' => $p->getCategorie()->value,
                    'variant' => $p->getVariant()?->value,
                    'nature' => $p->getNature()?->value,
                    'quantite' => $s->getQuantite(),
                    'scope' => $s->getScope()->value,
                    'dateReference' => $s->getDateReference()?->format('Y-m-d'),
                    'updatedAt' => $s->getUpdatedAt()->format(\DateTimeInterface::ATOM),
                ];
            }

            $imprimanteId = $request->query->get('imprimanteId');
            $imprimanteId = is_numeric($imprimanteId) ? (int) $imprimanteId : null;
            $imprimanteFilter = null;
            if ($imprimanteId !== null) {
                foreach ($allImprimantes as $imp) {
                    if ($imp->getId() === $imprimanteId) {
                        $imprimanteFilter = $imp;
                        break;
                    }
                }
            }

            $piecesById = [];
            $imprimantesToProcess = $imprimanteFilter ? [$imprimanteFilter] : $imprimantes;
            foreach ($imprimantesToProcess as $imp) {
                $modele = $imp->getModele();
                if (!$modele) {
                    continue;
                }
                foreach ($modele->getPieces() as $p) {
                    if ($p->getNature() === NaturePiece::CONSUMABLE) {
                        $piecesById[$p->getId()] = $p;
                    }
                }
            }

            $stockGeneralByPiece = [];
            $stockSiteByPiece = [];
            foreach ($this->em->getRepository(Stock::class)->findBy($this->buildGeneralStockCriteria(), []) as $s) {
                $piece = $s->getPiece();
                if ($piece) {
                    $stockGeneralByPiece[$piece->getId()] = ($stockGeneralByPiece[$piece->getId()] ?? 0) + $s->getQuantite();
                }
            }
            foreach ($stocks as $s) {
                $piece = $s->getPiece();
                if ($piece) {
                    $pieceId = $piece->getId();
                    if ($pieceId !== null) {
                        $stockSiteByPiece[$pieceId] = ($stockSiteByPiece[$pieceId] ?? 0) + $s->getQuantite();
                    }
                }
            }

            $ref = trim((string) $request->query->get('ref', ''));
            $refBis = trim((string) $request->query->get('refBis', ''));
            $categorie = trim((string) $request->query->get('categorie', ''));
            $modeleId = $request->query->get('modeleId');
            $modeleId = is_numeric($modeleId) ? (int) $modeleId : null;
            $piecesAvecStocks = [];
            foreach ($piecesById as $p) {
                $pieceId = $p->getId();
                if ($pieceId === null) {
                    continue;
                }
                if (!$this->pieceMatchesSearch($p, $ref, $refBis, $categorie, $modeleId)) {
                    continue;
                }
                $modeles = [];
                foreach ($p->getModeles() as $m) {
                    $modeles[] = [
                        'id' => $m->getId(),
                        'nom' => $m->getNom(),
                        'constructeur' => $m->getConstructeur(),
                    ];
                }
                $piecesAvecStocks[] = [
                    'pieceId' => $pieceId,
                    'reference' => $p->getReference(),
                    'refBis' => $p->getRefBis(),
                    'libelle' => $p->getLibelle(),
                    'type' => $p->getTypeDisplay(),
                    'categorie' => $p->getCategorie()->value,
                    'variant' => $p->getVariant()?->value,
                    'nature' => $p->getNature()?->value,
                    'modeles' => $modeles,
                    'quantiteStockGeneral' => $stockGeneralByPiece[$pieceId] ?? 0,
                    'quantiteStockSite' => $stockSiteByPiece[$pieceId] ?? 0,
                    'quantiteStockSiteAdminOnly' => $this->isAdmin() ? $this->findScopeQuantity($site, $p, StockScope::ADMIN_ONLY) : 0,
                ];
            }
            usort($piecesAvecStocks, static fn ($a, $b) => strcmp($a['reference'], $b['reference']));

            return new JsonResponse([
                'id' => $site->getId(),
                'nom' => $site->getNom(),
                'isHidden' => $site->isHidden(),
                'hasTAlert' => $site->getId() !== null ? $this->hasActiveTAlertOnSite($site->getId()) : false,
                'createdAt' => $site->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'imprimantes' => $imprimantesData,
                'anciennesImprimantes' => $anciennesImprimantesData,
                'stocks' => $stocksData,
                'piecesAvecStocks' => $piecesAvecStocks,
                'contacts' => $this->siteContactsToArray($site),
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            return new JsonResponse([
                'error' => 'Erreur serveur: ' . $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/{id}/visibility', name: 'visibility_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function updateVisibility(int $id, Request $request): JsonResponse|Response
    {
        if (!$this->isAdmin()) {
            return new JsonResponse(['error' => 'Acces refuse'], Response::HTTP_FORBIDDEN);
        }

        $site = $this->em->getRepository(Site::class)->find($id);
        if (!$site) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data) || !array_key_exists('isHidden', $data)) {
            return new JsonResponse(['error' => 'Body attendu: { "isHidden": boolean }'], Response::HTTP_BAD_REQUEST);
        }

        $site->setIsHidden((bool) $data['isHidden']);
        $this->em->flush();

        return new JsonResponse([
            'id' => $site->getId(),
            'nom' => $site->getNom(),
            'isHidden' => $site->isHidden(),
        ], Response::HTTP_OK);
    }

    /**
     * GET /api/sites/{id}/deletion-preview : ce que la suppression emporterait et ce qui la bloque.
     */
    #[Route('/{id}/deletion-preview', name: 'deletion_preview', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function deletionPreview(int $id): JsonResponse
    {
        if (!$this->canManageSites()) {
            return new JsonResponse(['error' => 'Action reservee admin'], Response::HTTP_FORBIDDEN);
        }

        $site = $this->em->getRepository(Site::class)->find($id);
        if (!$site instanceof Site || !$this->canAccessSite($site)) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse($this->siteDeletion->preview($site), Response::HTTP_OK);
    }

    /**
     * DELETE /api/sites/{id} body { "confirmName": "<nom du site>" }
     * Supprime le site et ses imprimantes (rapports, alertes, affectations, evenements toner).
     * Refuse (409) si contrats, facturation ou interventions sont rattaches au site ou a ses imprimantes.
     */
    #[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $id, Request $request): JsonResponse
    {
        if (!$this->canManageSites()) {
            return new JsonResponse(['error' => 'Action reservee admin'], Response::HTTP_FORBIDDEN);
        }

        $site = $this->em->getRepository(Site::class)->find($id);
        if (!$site instanceof Site || !$this->canAccessSite($site)) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);
        $confirmName = \is_array($data) ? trim((string) ($data['confirmName'] ?? '')) : '';
        if (mb_strtolower($confirmName) !== mb_strtolower(trim($site->getNom()))) {
            return new JsonResponse(['error' => 'Confirmation invalide: saisir le nom exact du site'], Response::HTTP_BAD_REQUEST);
        }

        $preview = $this->siteDeletion->preview($site);
        if (!$preview['deletable']) {
            return new JsonResponse([
                'error' => 'Suppression impossible: le site ou ses imprimantes sont lies a des contrats, de la facturation ou des interventions.',
                'preview' => $preview,
            ], Response::HTTP_CONFLICT);
        }

        $user = $this->getUser();
        $summary = $this->siteDeletion->delete($site);

        $this->logger->warning('Site supprime avec ses imprimantes', [
            'siteId' => $summary['site']['id'],
            'siteNom' => $summary['site']['nom'],
            'par' => $user instanceof User ? $user->getEmail() : null,
            'supprime' => $summary['deleted'],
            'numerosSerie' => array_column($summary['imprimantes'], 'numeroSerie'),
        ]);

        return new JsonResponse(['ok' => true, 'deleted' => $summary['deleted']], Response::HTTP_OK);
    }

    #[Route('/{id}/contacts', name: 'contact_link_create', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function addContact(int $id, Request $request): JsonResponse|Response
    {
        if (!$this->canManageSites()) {
            return new JsonResponse(['error' => 'Action reservee admin'], Response::HTTP_FORBIDDEN);
        }

        $site = $this->em->getRepository(Site::class)->find($id);
        if (!$site instanceof Site || !$this->canAccessSite($site)) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data) || !isset($data['contactId']) || !is_numeric($data['contactId'])) {
            return new JsonResponse(['error' => 'contactId requis'], Response::HTTP_BAD_REQUEST);
        }

        $contact = $this->em->getRepository(Contact::class)->find((int) $data['contactId']);
        if (!$contact instanceof Contact) {
            return new JsonResponse(['error' => 'Contact introuvable'], Response::HTTP_NOT_FOUND);
        }

        $link = $this->findSiteContactLink($site, $contact);
        if (!$link instanceof SiteContact) {
            $link = new SiteContact();
            $link->setSite($site)->setContact($contact);
            $this->em->persist($link);
        }

        $this->hydrateSiteContactLink($link, $data);
        if ($link->isFavorite()) {
            $this->unsetOtherFavoriteSiteContacts($site, $link);
        }
        $this->em->flush();

        return new JsonResponse($this->siteContactToArray($link), Response::HTTP_OK);
    }

    #[Route('/{id}/contacts/{contactId}', name: 'contact_link_update', requirements: ['id' => '\d+', 'contactId' => '\d+'], methods: ['PATCH'])]
    public function updateContactLink(int $id, int $contactId, Request $request): JsonResponse|Response
    {
        if (!$this->canManageSites()) {
            return new JsonResponse(['error' => 'Action reservee admin'], Response::HTTP_FORBIDDEN);
        }

        $site = $this->em->getRepository(Site::class)->find($id);
        $contact = $this->em->getRepository(Contact::class)->find($contactId);
        if (!$site instanceof Site || !$this->canAccessSite($site) || !$contact instanceof Contact) {
            return new JsonResponse(['error' => 'Liaison introuvable'], Response::HTTP_NOT_FOUND);
        }

        $link = $this->findSiteContactLink($site, $contact);
        if (!$link instanceof SiteContact) {
            return new JsonResponse(['error' => 'Liaison introuvable'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return new JsonResponse(['error' => 'JSON invalide'], Response::HTTP_BAD_REQUEST);
        }

        $this->hydrateSiteContactLink($link, $data);
        if ($link->isFavorite()) {
            $this->unsetOtherFavoriteSiteContacts($site, $link);
        }
        $this->em->flush();

        return new JsonResponse($this->siteContactToArray($link), Response::HTTP_OK);
    }

    #[Route('/{id}/contacts/{contactId}', name: 'contact_link_delete', requirements: ['id' => '\d+', 'contactId' => '\d+'], methods: ['DELETE'])]
    public function removeContactLink(int $id, int $contactId): JsonResponse|Response
    {
        if (!$this->canManageSites()) {
            return new JsonResponse(['error' => 'Action reservee admin'], Response::HTTP_FORBIDDEN);
        }

        $site = $this->em->getRepository(Site::class)->find($id);
        $contact = $this->em->getRepository(Contact::class)->find($contactId);
        if (!$site instanceof Site || !$this->canAccessSite($site) || !$contact instanceof Contact) {
            return new JsonResponse(['error' => 'Liaison introuvable'], Response::HTTP_NOT_FOUND);
        }

        $link = $this->findSiteContactLink($site, $contact);
        if (!$link instanceof SiteContact) {
            return new JsonResponse(['error' => 'Liaison introuvable'], Response::HTTP_NOT_FOUND);
        }

        $this->em->remove($link);
        $this->em->flush();

        return new JsonResponse(['ok' => true], Response::HTTP_OK);
    }

    private function pieceMatchesSearch(
        Piece $p,
        string $ref,
        string $refBis,
        string $categorie,
        ?int $modeleId
    ): bool {
        if ($ref !== '' && stripos($p->getReference(), $ref) === false) {
            return false;
        }
        $pRefBis = $p->getRefBis() ?? '';
        if ($refBis !== '' && stripos($pRefBis, $refBis) === false) {
            return false;
        }
        if ($categorie !== '' && strtoupper($categorie) !== $p->getCategorie()->value) {
            return false;
        }
        if ($modeleId !== null) {
            $match = false;
            foreach ($p->getModeles() as $m) {
                if ($m->getId() === $modeleId) {
                    $match = true;
                    break;
                }
            }
            if (!$match) {
                return false;
            }
        }
        return true;
    }

    private function imprimanteToArray(Imprimante $imprimante, ?RapportImprimante $lastRapport = null, array $serialConflictSites = []): array
    {
        $site = $imprimante->getSite();
        $lastRapport ??= $this->findLatestRapportForImprimante($imprimante);
        return [
            'id' => $imprimante->getId(),
            'numeroSerie' => $imprimante->getNumeroSerie(),
            'serialConflictSites' => $serialConflictSites,
            'isManual' => $imprimante->isManual(),
            'modele' => $imprimante->getModeleNom(),
            'constructeur' => $imprimante->getConstructeur(),
            'modeleId' => $imprimante->getModele()?->getId(),
            'emplacement' => $imprimante->getEmplacement(),
            'gerer' => $imprimante->isGerer(),
            'color' => $imprimante->isColor(),
            'ipAddress' => $imprimante->getIpAddress(),
            'site' => $site ? ['id' => $site->getId(), 'nom' => $site->getNom()] : null,
            'lastReport' => $lastRapport ? [
                'dateScan' => $lastRapport->getDateScan()?->format(\DateTimeInterface::ATOM),
                'lastScanDate' => $lastRapport->getLastScanDate()?->format(\DateTimeInterface::ATOM),
                'blackLevel' => $lastRapport->getBlackLevel(),
                'cyanLevel' => $lastRapport->getCyanLevel(),
                'magentaLevel' => $lastRapport->getMagentaLevel(),
                'yellowLevel' => $lastRapport->getYellowLevel(),
                'wasteLevel' => $lastRapport->getWasteLevel(),
            ] : null,
            'createdAt' => $imprimante->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'updatedAt' => $imprimante->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    private function findLatestRapportForImprimante(Imprimante $imprimante): ?RapportImprimante
    {
        $imprimanteId = $imprimante->getId();
        if ($imprimanteId === null) {
            return null;
        }

        $latestRapportsByImprimanteId = $this->findLatestRapportsByImprimante([$imprimante]);

        return $latestRapportsByImprimanteId[$imprimanteId] ?? null;
    }

    /**
     * @param list<Imprimante> $imprimantes
     * @return array<int, RapportImprimante>
     */
    private function findLatestRapportsByImprimante(array $imprimantes): array
    {
        $imprimanteIds = array_values(array_filter(array_map(
            static fn (Imprimante $imprimante): ?int => $imprimante->getId(),
            $imprimantes
        ), static fn (?int $id): bool => $id !== null));

        if ($imprimanteIds === []) {
            return [];
        }

        /** @var list<RapportImprimante> $rapports */
        $rapports = $this->em->getRepository(RapportImprimante::class)
            ->createQueryBuilder('rapport')
            ->addSelect('CASE WHEN rapport.lastScanDate IS NULL THEN rapport.dateScan ELSE rapport.lastScanDate END AS HIDDEN effectiveScanDate')
            ->where('rapport.imprimante IN (:imprimanteIds)')
            ->setParameter('imprimanteIds', $imprimanteIds)
            ->orderBy('effectiveScanDate', 'DESC')
            ->addOrderBy('rapport.id', 'DESC')
            ->getQuery()
            ->getResult();

        $latestRapportsByImprimanteId = [];
        foreach ($rapports as $rapport) {
            $imprimanteId = $rapport->getImprimante()?->getId();
            if ($imprimanteId === null || isset($latestRapportsByImprimanteId[$imprimanteId])) {
                continue;
            }

            $latestRapportsByImprimanteId[$imprimanteId] = $rapport;
        }

        return $latestRapportsByImprimanteId;
    }

    private function buildStockCriteriaForSite(Site $site): array
    {
        $criteria = ['site' => $site];
        if (!$this->isAdmin()) {
            $criteria['scope'] = StockScope::TECH_VISIBLE;
        }
        return $criteria;
    }

    private function buildGeneralStockCriteria(): array
    {
        $criteria = ['site' => null];
        if (!$this->isAdmin()) {
            $criteria['scope'] = StockScope::TECH_VISIBLE;
        }
        return $criteria;
    }

    private function findScopeQuantity(Site $site, Piece $piece, StockScope $scope): int
    {
        $stock = $this->em->getRepository(Stock::class)->findOneBy([
            'site' => $site,
            'piece' => $piece,
            'scope' => $scope,
        ]);

        return $stock?->getQuantite() ?? 0;
    }

    private function isAdmin(): bool
    {
        return $this->isGranted(User::ROLE_ADMIN) || $this->isGranted(User::ROLE_SUPER_ADMIN);
    }

    private function canManageSites(): bool
    {
        return $this->isGranted(User::PERM_SITES);
    }

    private function hydrateSiteContactLink(SiteContact $link, array $data): void
    {
        if (array_key_exists('role', $data)) {
            $role = trim((string) ($data['role'] ?? ''));
            $link->setRole($role !== '' ? mb_substr($role, 0, 80) : null);
        }
        if (array_key_exists('favorite', $data)) {
            $link->setFavorite((bool) $data['favorite']);
        }
        if (array_key_exists('notes', $data)) {
            $notes = trim((string) ($data['notes'] ?? ''));
            $link->setNotes($notes !== '' ? $notes : null);
        }
    }

    private function unsetOtherFavoriteSiteContacts(Site $site, SiteContact $currentLink): void
    {
        /** @var list<SiteContact> $links */
        $links = $this->em->getRepository(SiteContact::class)->findBy([
            'site' => $site,
            'favorite' => true,
        ]);

        foreach ($links as $link) {
            if ($link === $currentLink || $link->getId() === $currentLink->getId()) {
                continue;
            }
            $link->setFavorite(false);
        }
    }

    private function findSiteContactLink(Site $site, Contact $contact): ?SiteContact
    {
        /** @var SiteContact|null $link */
        $link = $this->em->getRepository(SiteContact::class)->findOneBy([
            'site' => $site,
            'contact' => $contact,
        ]);

        return $link;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function siteContactsToArray(Site $site): array
    {
        $links = $this->em->getRepository(SiteContact::class)->findBy(['site' => $site]);
        $data = array_map(fn (SiteContact $link): array => $this->siteContactToArray($link), $links);
        usort($data, static function (array $a, array $b): int {
            if ($a['favorite'] !== $b['favorite']) {
                return $a['favorite'] ? -1 : 1;
            }

            return strcmp((string) $a['displayName'], (string) $b['displayName']);
        });

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function siteContactToArray(SiteContact $link): array
    {
        $contact = $link->getContact();

        return [
            'linkId' => $link->getId(),
            'id' => $contact->getId(),
            'displayName' => $contact->getDisplayName(),
            'email' => $contact->getEmail(),
            'emailAddresses' => $contact->getEmailAddresses() ?? [],
            'mobilePhone' => $contact->getMobilePhone(),
            'businessPhone' => $contact->getBusinessPhone(),
            'phoneNumbers' => $contact->getPhoneNumbers() ?? [],
            'companyName' => $contact->getCompanyName(),
            'jobTitle' => $contact->getJobTitle(),
            'businessAddress' => $contact->getBusinessAddress(),
            'homeAddress' => $contact->getHomeAddress(),
            'otherAddress' => $contact->getOtherAddress(),
            'contactNotes' => $contact->getNotes(),
            'role' => $link->getRole(),
            'favorite' => $link->isFavorite(),
            'notes' => $link->getNotes(),
        ];
    }

    private function canAccessSite(Site $site): bool
    {
        if ($site->isHidden() && !$this->isAdmin()) {
            return false;
        }

        return true;
    }

    /**
     * @param list<int> $siteIds
     * @return array<int, bool>
     */
    private function findSitesWithActiveTAlert(array $siteIds): array
    {
        if ($siteIds === []) {
            return [];
        }

        $rows = $this->em->getRepository(Alerte::class)
            ->createQueryBuilder('alerte')
            ->select('DISTINCT site.id AS siteId')
            ->innerJoin('alerte.imprimante', 'imprimante')
            ->innerJoin('imprimante.site', 'site')
            ->andWhere('site.id IN (:siteIds)')
            ->andWhere('alerte.ignorer = false')
            ->andWhere(
                '(
                    (LOWER(alerte.motifAlerte) LIKE :tonerKeyword AND alerte.niveauPourcent IS NOT NULL AND alerte.niveauPourcent <= :tonerThreshold)
                    OR (
                        (LOWER(alerte.motifAlerte) LIKE :wasteKeywordA AND LOWER(alerte.motifAlerte) LIKE :wasteKeywordB)
                        OR (LOWER(alerte.piece) LIKE :wasteKeywordA AND LOWER(alerte.piece) LIKE :wasteKeywordB)
                    )
                )'
            )
            ->setParameter('siteIds', $siteIds)
            ->setParameter('tonerKeyword', '%toner%')
            ->setParameter('tonerThreshold', 20)
            ->setParameter('wasteKeywordA', '%bac%')
            ->setParameter('wasteKeywordB', '%recup%')
            ->getQuery()
            ->getArrayResult();

        $result = [];
        foreach ($rows as $row) {
            $id = isset($row['siteId']) ? (int) $row['siteId'] : 0;
            if ($id > 0) {
                $result[$id] = true;
            }
        }

        return $result;
    }

    private function hasActiveTAlertOnSite(int $siteId): bool
    {
        return $this->findSitesWithActiveTAlert([$siteId])[$siteId] ?? false;
    }
}
