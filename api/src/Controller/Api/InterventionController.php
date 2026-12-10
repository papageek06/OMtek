<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Alerte;
use App\Entity\Enum\InterventionApprovalStatus;
use App\Entity\Enum\InterventionBillingStatus;
use App\Entity\Enum\InterventionPriority;
use App\Entity\Enum\InterventionSource;
use App\Entity\Enum\InterventionStatus;
use App\Entity\Enum\InterventionType;
use App\Entity\Enum\CategoriePiece;
use App\Entity\Enum\NaturePiece;
use App\Entity\Enum\StockMovementReason;
use App\Entity\Enum\StockScope;
use App\Entity\Imprimante;
use App\Entity\Intervention;
use App\Entity\Piece;
use App\Entity\RapportImprimante;
use App\Entity\Site;
use App\Entity\StockMovement;
use App\Entity\User;
use App\Service\OperationNotificationService;
use App\Service\SiteWriteService;
use App\Service\StockMutationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/interventions', name: 'api_interventions_')]
class InterventionController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StockMutationService $stockMutationService,
        private readonly OperationNotificationService $operationNotifications,
        private readonly SiteWriteService $siteWrites,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'Non authentifie'], Response::HTTP_UNAUTHORIZED);
        }

        $qb = $this->em->getRepository(Intervention::class)->createQueryBuilder('i')
            ->leftJoin('i.site', 's')
            ->orderBy('i.createdAt', 'DESC');

        $status = InterventionStatus::tryFrom((string) $request->query->get('statut', ''));
        if ($status) {
            $qb->andWhere('i.status = :status')
                ->setParameter('status', $status->value);
        }

        $billingStatus = InterventionBillingStatus::tryFrom((string) $request->query->get('billingStatus', ''));
        if ($billingStatus && $this->isAdmin()) {
            $qb->andWhere('i.billingStatus = :billingStatus')
                ->setParameter('billingStatus', $billingStatus->value);
        }

        $approvalStatus = InterventionApprovalStatus::tryFrom((string) $request->query->get('approvalStatus', ''));
        if ($approvalStatus) {
            $qb->andWhere('i.approvalStatus = :approvalStatus')
                ->setParameter('approvalStatus', $approvalStatus->value);
        }

        $siteId = $request->query->get('siteId');
        if (is_numeric($siteId)) {
            $qb->andWhere('IDENTITY(i.site) = :siteId')
                ->setParameter('siteId', (int) $siteId);
        }

        $archived = $this->parseBooleanFilter($request->query->get('archived'));
        if (!$this->isAdmin()) {
            $qb->andWhere('i.archived = false');
            $qb->andWhere('s.isHidden = false');
        } elseif ($archived !== null) {
            $qb->andWhere('i.archived = :archived')
                ->setParameter('archived', $archived);
        }

        $interventions = $qb->getQuery()->getResult();
        $deliveryCatalog = $this->loadDeliveryCatalog($interventions);

        return new JsonResponse(array_map(
            fn (Intervention $intervention): array => $this->toArray($intervention, $deliveryCatalog),
            $interventions,
        ), Response::HTTP_OK);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): JsonResponse|Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'Non authentifie'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data) || !isset($data['siteId']) || !isset($data['type'])) {
            return new JsonResponse(['error' => 'siteId et type sont requis'], Response::HTTP_BAD_REQUEST);
        }

        $site = $this->em->getRepository(Site::class)->find((int) $data['siteId']);
        if (!$site) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }
        if ($site->isHidden() && !$this->isAdmin()) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }

        $notificationId = null;
        $response = $this->siteWrites->execute(
            $site,
            $user,
            $request,
            'intervention',
            function () use ($site, $user, $data, &$notificationId): JsonResponse {
                return $this->createForSite($site, $user, $data, $notificationId);
            },
            fn (int $id): JsonResponse => $this->show($id),
        );
        $this->operationNotifications->deliver($notificationId);

        return $response;
    }

    private function createForSite(Site $site, User $user, array $data, ?int &$notificationId): JsonResponse
    {
        $intervention = new Intervention();
        $intervention
            ->setSite($site)
            ->setCreatedBy($user);

        $error = $this->applyPayload($intervention, $this->sanitizePayloadForCurrentUser($data), false);
        if ($error !== null) {
            return new JsonResponse(['error' => $error], Response::HTTP_BAD_REQUEST);
        }

        $this->em->persist($intervention);
        $error = $this->syncDeliveryStockMovements($intervention, $user);
        if ($error !== null) {
            return new JsonResponse(['error' => $error], Response::HTTP_BAD_REQUEST);
        }
        $this->em->flush();
        if ($intervention->getStatus() === InterventionStatus::TERMINEE) {
            $notificationId = $this->recordCompletedIntervention($intervention, $user);
        }

        return new JsonResponse($this->toArray($intervention), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        $intervention = $this->em->getRepository(Intervention::class)->find($id);
        if (!$intervention) {
            return new JsonResponse(['error' => 'Intervention non trouvee'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canAccess($intervention)) {
            return new JsonResponse(['error' => 'Acces refuse'], Response::HTTP_FORBIDDEN);
        }

        return new JsonResponse($this->toArray($intervention), Response::HTTP_OK);
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function update(int $id, Request $request): JsonResponse|Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'Non authentifie'], Response::HTTP_UNAUTHORIZED);
        }

        $intervention = $this->em->getRepository(Intervention::class)->find($id);
        if (!$intervention) {
            return new JsonResponse(['error' => 'Intervention non trouvee'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canAccess($intervention)) {
            return new JsonResponse(['error' => 'Acces refuse'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return new JsonResponse(['error' => 'JSON invalide'], Response::HTTP_BAD_REQUEST);
        }

        $previousStatus = $intervention->getStatus();
        $error = $this->applyPayload($intervention, $this->sanitizePayloadForCurrentUser($data), true);
        if ($error !== null) {
            return new JsonResponse(['error' => $error], Response::HTTP_BAD_REQUEST);
        }

        $intervention->setUpdatedAt(new \DateTimeImmutable());
        $error = $this->syncDeliveryStockMovements($intervention, $user);
        if ($error !== null) {
            return new JsonResponse(['error' => $error], Response::HTTP_BAD_REQUEST);
        }
        $this->saveIntervention(
            $intervention,
            $user,
            $previousStatus !== InterventionStatus::TERMINEE && $intervention->getStatus() === InterventionStatus::TERMINEE,
        );

        return new JsonResponse($this->toArray($intervention), Response::HTTP_OK);
    }

    #[Route('/{id}/submit', name: 'submit', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function submit(int $id): JsonResponse|Response
    {
        $intervention = $this->em->getRepository(Intervention::class)->find($id);
        if (!$intervention) {
            return new JsonResponse(['error' => 'Intervention non trouvee'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canAccess($intervention)) {
            return new JsonResponse(['error' => 'Acces refuse'], Response::HTTP_FORBIDDEN);
        }
        if ($intervention->isArchived()) {
            return new JsonResponse(['error' => 'Intervention archivee'], Response::HTTP_BAD_REQUEST);
        }
        if ($intervention->getStatus() !== InterventionStatus::TERMINEE) {
            return new JsonResponse(['error' => 'Intervention doit etre terminee avant soumission'], Response::HTTP_BAD_REQUEST);
        }

        $now = new \DateTimeImmutable();
        $intervention
            ->setApprovalStatus(InterventionApprovalStatus::SUBMITTED)
            ->setSubmittedAt($now)
            ->setApprovedAt(null)
            ->setApprovedBy(null)
            ->setApprovalNote(null)
            ->setUpdatedAt($now);

        $this->em->flush();

        return new JsonResponse($this->toArray($intervention), Response::HTTP_OK);
    }

    #[Route('/{id}/approve', name: 'approve', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function approve(int $id, Request $request): JsonResponse|Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'Non authentifie'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->isAdmin()) {
            return new JsonResponse(['error' => 'Acces refuse'], Response::HTTP_FORBIDDEN);
        }

        $intervention = $this->em->getRepository(Intervention::class)->find($id);
        if (!$intervention) {
            return new JsonResponse(['error' => 'Intervention non trouvee'], Response::HTTP_NOT_FOUND);
        }
        if ($intervention->isArchived()) {
            return new JsonResponse(['error' => 'Intervention archivee'], Response::HTTP_BAD_REQUEST);
        }
        if ($intervention->getStatus() !== InterventionStatus::TERMINEE) {
            return new JsonResponse(['error' => 'Intervention doit etre terminee avant validation'], Response::HTTP_BAD_REQUEST);
        }
        if ($intervention->getApprovalStatus() !== InterventionApprovalStatus::SUBMITTED) {
            return new JsonResponse(['error' => 'Intervention non soumise a validation'], Response::HTTP_BAD_REQUEST);
        }

        $data = json_decode($request->getContent(), true);
        $approvalNote = null;
        if (\is_array($data) && array_key_exists('approvalNote', $data)) {
            $approvalNote = trim((string) $data['approvalNote']) ?: null;
        }

        $now = new \DateTimeImmutable();
        $intervention
            ->setApprovalStatus(InterventionApprovalStatus::APPROVED)
            ->setSubmittedAt($intervention->getSubmittedAt() ?? $now)
            ->setApprovedAt($now)
            ->setApprovedBy($user)
            ->setApprovalNote($approvalNote)
            ->setUpdatedAt($now);

        $this->em->flush();

        return new JsonResponse($this->toArray($intervention), Response::HTTP_OK);
    }

    #[Route('/{id}/reject', name: 'reject', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function reject(int $id, Request $request): JsonResponse|Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'Non authentifie'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->isAdmin()) {
            return new JsonResponse(['error' => 'Acces refuse'], Response::HTTP_FORBIDDEN);
        }

        $intervention = $this->em->getRepository(Intervention::class)->find($id);
        if (!$intervention) {
            return new JsonResponse(['error' => 'Intervention non trouvee'], Response::HTTP_NOT_FOUND);
        }
        if ($intervention->isArchived()) {
            return new JsonResponse(['error' => 'Intervention archivee'], Response::HTTP_BAD_REQUEST);
        }
        if (
            $intervention->getApprovalStatus() !== InterventionApprovalStatus::SUBMITTED
            && $intervention->getApprovalStatus() !== InterventionApprovalStatus::APPROVED
        ) {
            return new JsonResponse(['error' => 'Intervention non soumise a validation'], Response::HTTP_BAD_REQUEST);
        }

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return new JsonResponse(['error' => 'JSON invalide'], Response::HTTP_BAD_REQUEST);
        }
        $approvalNote = trim((string) ($data['approvalNote'] ?? ''));
        if ($approvalNote === '') {
            return new JsonResponse(['error' => 'approvalNote requis pour un rejet'], Response::HTTP_BAD_REQUEST);
        }

        $now = new \DateTimeImmutable();
        $intervention
            ->setApprovalStatus(InterventionApprovalStatus::REJECTED)
            ->setApprovedAt($now)
            ->setApprovedBy($user)
            ->setApprovalNote($approvalNote)
            ->setUpdatedAt($now);

        $this->em->flush();

        return new JsonResponse($this->toArray($intervention), Response::HTTP_OK);
    }

    private function saveIntervention(Intervention $intervention, User $actor, bool $completed): void
    {
        if (!$completed) {
            $this->em->flush();
            return;
        }

        $id = $this->em->getConnection()->transactional(function () use ($intervention, $actor): ?int {
            $this->em->flush();

            return $this->recordCompletedIntervention($intervention, $actor);
        });
        $this->operationNotifications->deliver($id);
    }

    private function recordCompletedIntervention(Intervention $intervention, User $actor): ?int
    {
        $site = $intervention->getSite();
        $delivery = $intervention->getType() === InterventionType::LIVRAISON_TONER;
        $technician = $delivery ? $actor : ($intervention->getAssignedTo() ?? $actor);
        $date = $intervention->getClosedAt() ?? $intervention->getUpdatedAt();
        $lines = [
            sprintf('Référence : #%d', $intervention->getId()),
            'Date : ' . $date->format('d/m/Y H:i'),
            ($delivery ? 'Auteur : ' : 'Technicien : ') . trim($technician->getFirstName() . ' ' . $technician->getLastName()),
        ];

        $printer = $intervention->getImprimante();
        if ($printer !== null) {
            $lines[] = 'Imprimante : ' . $printer->getModeleNom()
                . ($printer->getNumeroSerie() ? ' - ' . $printer->getNumeroSerie() : '');
            array_push($lines, ...$this->printerCounterLines($printer, $site));
        } else {
            $lines[] = 'Compteurs imprimante : aucune imprimante associée.';
        }

        if ($delivery) {
            $lines[] = '';
            $lines[] = 'Pièces livrées';
            foreach ($this->parseDeliveryLines($intervention->getDescription()) as $line) {
                $piece = $this->em->getRepository(Piece::class)->findOneBy(['reference' => $line['reference']]);
                $lines[] = sprintf('%s - %s : %d', $line['reference'], $piece?->getLibelle() ?? 'Pièce', $line['quantity']);
            }
        } else {
            $lines[] = '';
            $lines[] = $intervention->getTitle();
            $lines[] = $intervention->getDescription() ?? '';
            $movements = $this->findStockMovementsForIntervention($intervention, false);
            if ($movements !== []) {
                $lines[] = '';
                $lines[] = 'Mouvements du stock visible';
                foreach ($movements as $movement) {
                    $piece = $movement->getPiece();
                    $lines[] = sprintf('%s - %s : %+d', $piece->getReference(), $piece->getLibelle(), $movement->getQuantityDelta());
                }
            }
        }

        return $this->operationNotifications->record(
            $delivery ? 'delivery' : 'intervention',
            $site,
            'intervention-' . $intervention->getId(),
            $lines,
            $intervention,
        );
    }

    /** @return list<string> */
    private function printerCounterLines(Imprimante $printer, Site $site): array
    {
        $report = $this->em->getRepository(RapportImprimante::class)->createQueryBuilder('r')
            ->addSelect('COALESCE(r.lastScanDate, r.dateScan) AS HIDDEN readingDate')
            ->where('r.imprimante = :printer')
            ->andWhere('r.siteSnapshot IS NULL OR r.siteSnapshot = :site')
            ->setParameter('printer', $printer)
            ->setParameter('site', $site)
            ->orderBy('readingDate', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$report instanceof RapportImprimante) {
            return ['Compteurs imprimante : aucune remontée disponible.'];
        }

        $date = $report->getLastScanDate() ?? $report->getDateScan();
        $lines = [$date === null
            ? 'Compteurs imprimante (date du relevé inconnue)'
            : 'Compteurs imprimante (relevé du ' . $date->format('d/m/Y H:i') . ')'];
        $counters = [
            'Total noir et blanc' => $report->getMonoLifeCount(),
            'Total couleur' => $report->getColorLifeCount(),
            'Noir et blanc petit format' => $report->getSmallMonoCount(),
            'Noir et blanc grand format' => $report->getLargeMonoCount(),
            'Couleur petit format' => $report->getSmallColorCount(),
            'Couleur grand format' => $report->getLargeColorCount(),
        ];
        foreach ($counters as $label => $value) {
            if ($value !== null && trim($value) !== '') {
                $lines[] = $label . ' : ' . $value;
            }
        }
        if (count($lines) === 1) {
            $lines[] = 'Aucune valeur de compteur renseignée.';
        }

        return $lines;
    }

    private function canAccess(Intervention $intervention): bool
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return false;
        }
        if ($this->isAdmin()) {
            return true;
        }

        if ($intervention->getSite()->isHidden()) {
            return false;
        }

        return !$intervention->isArchived();
    }

    private function isAdmin(): bool
    {
        return $this->isGranted(User::ROLE_ADMIN) || $this->isGranted(User::ROLE_SUPER_ADMIN);
    }

    private function sanitizePayloadForCurrentUser(array $data): array
    {
        if ($this->isAdmin()) {
            return $data;
        }

        unset(
            $data['billingStatus'],
            $data['archived'],
            $data['archivedAt'],
            $data['assignedToUserId'],
            $data['interventionDurationMinutes'],
            $data['interventionLaborCostHt'],
            $data['interventionPartsCostHt'],
            $data['interventionTravelCostHt'],
            $data['interventionTotalCostHt'],
            $data['interventionBillingNotes'],
            $data['approvalStatus'],
            $data['submittedAt'],
            $data['approvedAt'],
            $data['approvedByUserId'],
            $data['approvalNote'],
        );

        return $data;
    }

    private function applyPayload(Intervention $intervention, array $data, bool $isUpdate): ?string
    {
        $recomputeInterventionTotal = false;

        if (!$isUpdate || isset($data['type'])) {
            $type = InterventionType::tryFrom((string) ($data['type'] ?? ''));
            if (!$type) {
                return 'Type intervention invalide';
            }
            $intervention->setType($type);
        }

        if (!$isUpdate || isset($data['title'])) {
            $title = trim((string) ($data['title'] ?? ''));
            if ($title === '') {
                $title = $intervention->getType()->value . ' - ' . $intervention->getSite()->getNom();
            }
            $intervention->setTitle(mb_substr($title, 0, 160));
        }

        if (array_key_exists('description', $data)) {
            $intervention->setDescription(trim((string) $data['description']) ?: null);
        }
        if (array_key_exists('notesTech', $data)) {
            $intervention->setNotesTech(trim((string) $data['notesTech']) ?: null);
        }
        if (array_key_exists('interventionDurationMinutes', $data)) {
            if ($data['interventionDurationMinutes'] === null || $data['interventionDurationMinutes'] === '') {
                $intervention->setInterventionDurationMinutes(null);
            } else {
                $duration = (int) $data['interventionDurationMinutes'];
                if ($duration < 0) {
                    return 'interventionDurationMinutes doit etre >= 0';
                }
                $intervention->setInterventionDurationMinutes($duration);
            }
        }
        if (array_key_exists('interventionLaborCostHt', $data)) {
            if ($data['interventionLaborCostHt'] === null || $data['interventionLaborCostHt'] === '') {
                $intervention->setInterventionLaborCostHt(null);
            } else {
                $laborCost = $this->normalizeDecimal($data['interventionLaborCostHt'], 2);
                if ($laborCost === null || str_starts_with($laborCost, '-')) {
                    return 'interventionLaborCostHt invalide';
                }
                $intervention->setInterventionLaborCostHt($laborCost);
            }
            $recomputeInterventionTotal = true;
        }
        if (array_key_exists('interventionPartsCostHt', $data)) {
            if ($data['interventionPartsCostHt'] === null || $data['interventionPartsCostHt'] === '') {
                $intervention->setInterventionPartsCostHt(null);
            } else {
                $partsCost = $this->normalizeDecimal($data['interventionPartsCostHt'], 2);
                if ($partsCost === null || str_starts_with($partsCost, '-')) {
                    return 'interventionPartsCostHt invalide';
                }
                $intervention->setInterventionPartsCostHt($partsCost);
            }
            $recomputeInterventionTotal = true;
        }
        if (array_key_exists('interventionTravelCostHt', $data)) {
            if ($data['interventionTravelCostHt'] === null || $data['interventionTravelCostHt'] === '') {
                $intervention->setInterventionTravelCostHt(null);
            } else {
                $travelCost = $this->normalizeDecimal($data['interventionTravelCostHt'], 2);
                if ($travelCost === null || str_starts_with($travelCost, '-')) {
                    return 'interventionTravelCostHt invalide';
                }
                $intervention->setInterventionTravelCostHt($travelCost);
            }
            $recomputeInterventionTotal = true;
        }
        if (array_key_exists('interventionBillingNotes', $data)) {
            $intervention->setInterventionBillingNotes(trim((string) $data['interventionBillingNotes']) ?: null);
        }
        if (isset($data['source'])) {
            $source = InterventionSource::tryFrom((string) $data['source']);
            if (!$source) {
                return 'Source intervention invalide';
            }
            $intervention->setSource($source);
        }
        if (isset($data['priorite'])) {
            $priorite = InterventionPriority::tryFrom((string) $data['priorite']);
            if (!$priorite) {
                return 'Priorite invalide';
            }
            $intervention->setPriorite($priorite);
        }
        if (isset($data['billingStatus'])) {
            $billingStatus = InterventionBillingStatus::tryFrom((string) $data['billingStatus']);
            if (!$billingStatus) {
                return 'Statut de facturation invalide';
            }
            $intervention->setBillingStatus($billingStatus);
        }
        if (isset($data['statut'])) {
            $status = InterventionStatus::tryFrom((string) $data['statut']);
            if (!$status) {
                return 'Statut invalide';
            }
            $intervention->setStatus($status);
            if ($status === InterventionStatus::TERMINEE && $intervention->getClosedAt() === null) {
                $intervention->setClosedAt(new \DateTimeImmutable());
            }
        }
        if (array_key_exists('startedAt', $data)) {
            $intervention->setStartedAt($this->parseDateTime($data['startedAt']));
        }
        if (array_key_exists('closedAt', $data)) {
            $intervention->setClosedAt($this->parseDateTime($data['closedAt']));
        }
        if (array_key_exists('archived', $data)) {
            $archived = (bool) $data['archived'];
            $intervention->setArchived($archived);
            if ($archived && $intervention->getArchivedAt() === null) {
                $intervention->setArchivedAt(new \DateTimeImmutable());
            }
            if (!$archived) {
                $intervention->setArchivedAt(null);
            }
        }
        if (array_key_exists('archivedAt', $data)) {
            $intervention->setArchivedAt($this->parseDateTime($data['archivedAt']));
            $intervention->setArchived($intervention->getArchivedAt() !== null);
        }
        if (array_key_exists('assignedToUserId', $data)) {
            $assignedTo = $data['assignedToUserId'] ? $this->em->getRepository(User::class)->find((int) $data['assignedToUserId']) : null;
            if ($data['assignedToUserId'] && !$assignedTo) {
                return 'Utilisateur assigne introuvable';
            }
            $intervention->setAssignedTo($assignedTo);
        }
        if (array_key_exists('imprimanteId', $data)) {
            $imprimante = $data['imprimanteId'] ? $this->em->getRepository(Imprimante::class)->find((int) $data['imprimanteId']) : null;
            if ($data['imprimanteId'] && !$imprimante) {
                return 'Imprimante introuvable';
            }
            if ($imprimante && $imprimante->getSite()?->getId() !== $intervention->getSite()->getId()) {
                return 'Imprimante non liee au site de l intervention';
            }
            $intervention->setImprimante($imprimante);
        }
        if (array_key_exists('sourceAlerteId', $data)) {
            $alerte = $data['sourceAlerteId'] ? $this->em->getRepository(Alerte::class)->find((int) $data['sourceAlerteId']) : null;
            if ($data['sourceAlerteId'] && !$alerte) {
                return 'Alerte source introuvable';
            }
            $intervention->setSourceAlerte($alerte);
        }

        if ($recomputeInterventionTotal) {
            $this->recomputeInterventionTotalCost($intervention);
        }

        return null;
    }

    private function parseDateTime(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function parseBooleanFilter(mixed $value): ?bool
    {
        if ($value === null || $value === '' || $value === 'all') {
            return null;
        }

        if (\in_array($value, [true, 1, '1', 'true'], true)) {
            return true;
        }

        if (\in_array($value, [false, 0, '0', 'false'], true)) {
            return false;
        }

        return null;
    }

    private function recomputeInterventionTotalCost(Intervention $intervention): void
    {
        $labor = $intervention->getInterventionLaborCostHt();
        $parts = $intervention->getInterventionPartsCostHt();
        $travel = $intervention->getInterventionTravelCostHt();

        if ($labor === null && $parts === null && $travel === null) {
            $intervention->setInterventionTotalCostHt(null);
            return;
        }

        $totalCents = $this->toCents($labor ?? '0.00')
            + $this->toCents($parts ?? '0.00')
            + $this->toCents($travel ?? '0.00');

        $intervention->setInterventionTotalCostHt($this->fromCents($totalCents));
    }

    private function normalizeDecimal(mixed $value, int $scale): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $raw = str_replace(',', '.', trim((string) $value));
        if (!preg_match('/^-?\d+(?:\.\d+)?$/', $raw)) {
            return null;
        }

        $negative = str_starts_with($raw, '-');
        $unsigned = $negative ? substr($raw, 1) : $raw;
        [$intPart, $decPart] = array_pad(explode('.', $unsigned, 2), 2, '');
        $intPart = ltrim($intPart, '0');
        if ($intPart === '') {
            $intPart = '0';
        }
        $decPart = substr(str_pad($decPart, $scale, '0'), 0, $scale);

        return sprintf('%s%s.%s', $negative ? '-' : '', $intPart, $decPart);
    }

    private function toCents(string $amount): int
    {
        $normalized = $this->normalizeDecimal($amount, 2) ?? '0.00';
        $negative = str_starts_with($normalized, '-');
        $unsigned = $negative ? substr($normalized, 1) : $normalized;
        [$intPart, $decPart] = explode('.', $unsigned, 2);
        $cents = ((int) $intPart * 100) + (int) $decPart;

        return $negative ? -$cents : $cents;
    }

    private function fromCents(int $cents): string
    {
        $negative = $cents < 0;
        $abs = abs($cents);
        $units = intdiv($abs, 100);
        $dec = $abs % 100;

        return sprintf('%s%d.%02d', $negative ? '-' : '', $units, $dec);
    }

    private function syncDeliveryStockMovements(Intervention $intervention, User $user): ?string
    {
        if ($intervention->getType() !== InterventionType::LIVRAISON_TONER) {
            return null;
        }

        $deliveryLabel = $intervention->getStartedAt()?->format('d/m/Y')
            ?? $intervention->getClosedAt()?->format('d/m/Y')
            ?? (new \DateTimeImmutable())->format('d/m/Y');
        $currentByPieceId = $this->getDeliveryStockMovementTotals($intervention);
        $desiredByPieceId = [];

        if ($intervention->getStatus() === InterventionStatus::TERMINEE) {
            foreach ($this->parseDeliveryLines($intervention->getDescription()) as $line) {
                $piece = $this->em->getRepository(Piece::class)->findOneBy(['reference' => $line['reference']]);
                if (!$piece) {
                    return sprintf('Piece introuvable pour la livraison: %s', $line['reference']);
                }
                if (!$this->isConsumablePiece($piece)) {
                    continue;
                }

                $pieceId = $piece->getId();
                if ($pieceId === null) {
                    continue;
                }

                $desiredByPieceId[$pieceId] ??= ['piece' => $piece, 'quantity' => 0];
                $desiredByPieceId[$pieceId]['quantity'] += $line['quantity'];
            }
        }

        $pieceIds = array_unique(array_merge(array_keys($desiredByPieceId), array_keys($currentByPieceId)));
        foreach ($pieceIds as $pieceId) {
            $desiredQuantity = $desiredByPieceId[$pieceId]['quantity'] ?? 0;
            $currentQuantity = $currentByPieceId[$pieceId]['quantity'] ?? 0;
            $quantityDelta = $desiredQuantity - $currentQuantity;
            if ($quantityDelta === 0) {
                continue;
            }

            $piece = $desiredByPieceId[$pieceId]['piece'] ?? $currentByPieceId[$pieceId]['piece'] ?? null;
            if (!$piece) {
                continue;
            }

            $commentaire = match ($intervention->getStatus()) {
                InterventionStatus::TERMINEE => sprintf('Synchronisation livraison terminee du %s', $deliveryLabel),
                InterventionStatus::ANNULEE => sprintf('Annulation livraison du %s', $deliveryLabel),
                default => sprintf('Livraison non terminee du %s: stock client neutralise', $deliveryLabel),
            };

            try {
                $this->stockMutationService->applyMovement(
                    $piece,
                    $intervention->getSite(),
                    $quantityDelta,
                    $user,
                    StockScope::TECH_VISIBLE,
                    StockMovementReason::LIVRAISON,
                    $commentaire,
                    $intervention,
                );
            } catch (\RuntimeException|\InvalidArgumentException $e) {
                return $e->getMessage();
            }
        }

        return null;
    }

    /**
     * @return array<int, array{piece: Piece, quantity: int}>
     */
    private function getDeliveryStockMovementTotals(Intervention $intervention): array
    {
        if ($intervention->getId() === null) {
            return [];
        }

        $movements = $this->em->getRepository(StockMovement::class)->createQueryBuilder('sm')
            ->addSelect('p')
            ->join('sm.piece', 'p')
            ->andWhere('sm.intervention = :intervention')
            ->andWhere('sm.reason = :reason')
            ->andWhere('sm.stockScope = :stockScope')
            ->setParameter('intervention', $intervention)
            ->setParameter('reason', StockMovementReason::LIVRAISON->value)
            ->setParameter('stockScope', StockScope::TECH_VISIBLE->value)
            ->getQuery()
            ->getResult();

        $totals = [];
        foreach ($movements as $movement) {
            if (!$movement instanceof StockMovement) {
                continue;
            }

            $piece = $movement->getPiece();
            $pieceId = $piece->getId();
            if ($pieceId === null) {
                continue;
            }

            $totals[$pieceId] ??= ['piece' => $piece, 'quantity' => 0];
            $totals[$pieceId]['quantity'] += $movement->getQuantityDelta();
        }

        return $totals;
    }

    private function isConsumablePiece(Piece $piece): bool
    {
        if ($piece->getNature()) {
            return $piece->getNature() === NaturePiece::CONSUMABLE;
        }

        return \in_array($piece->getCategorie(), [CategoriePiece::TONER, CategoriePiece::BAC_RECUP], true);
    }

    /**
     * @return list<array{reference: string, quantity: int}>
     */
    private function parseDeliveryLines(?string $description): array
    {
        if (!$description) {
            return [];
        }

        $linesByReference = [];
        foreach (preg_split('/\R/u', $description) ?: [] as $rawLine) {
            $line = trim($rawLine);
            if (!str_starts_with($line, '- ')) {
                continue;
            }

            $line = preg_replace(
                '/\s+\((?:stock client incremente|pose directe, stock client non incremente)\)\s*$/iu',
                '',
                $line
            ) ?? $line;
            $body = trim(substr($line, 2));
            if (!preg_match('/:\s*(\d+)\s*$/u', $body, $matches)) {
                continue;
            }

            $quantity = (int) $matches[1];
            if ($quantity <= 0) {
                continue;
            }

            $withoutQuantity = trim(substr($body, 0, -strlen($matches[0])));
            $referenceSegment = preg_split('/\s+-\s+/u', $withoutQuantity, 2)[0] ?? '';
            $reference = trim(preg_split('/\s+\/\s+/u', $referenceSegment, 2)[0] ?? '');
            if ($reference === '') {
                continue;
            }

            $linesByReference[$reference] = ($linesByReference[$reference] ?? 0) + $quantity;
        }

        $lines = [];
        foreach ($linesByReference as $reference => $quantity) {
            $lines[] = ['reference' => $reference, 'quantity' => $quantity];
        }

        return $lines;
    }

    /** @param list<Intervention> $interventions */
    private function loadDeliveryCatalog(array $interventions): array
    {
        $references = [];
        foreach ($interventions as $intervention) {
            if ($intervention->getType() !== InterventionType::LIVRAISON_TONER) {
                continue;
            }
            foreach ($this->parseDeliveryLines($intervention->getDescription()) as $line) {
                $references[$line['reference']] = $line['reference'];
            }
        }

        $catalog = [];
        if ($references !== []) {
            foreach ($this->em->getRepository(Piece::class)->findBy(['reference' => array_values($references)]) as $piece) {
                $catalog[$piece->getReference()] = [
                    'reference' => $piece->getReference(),
                    'refBis' => $piece->getRefBis(),
                    'variant' => $piece->getVariant()?->value,
                ];
            }
        }

        return $catalog;
    }

    private function toArray(Intervention $intervention, ?array $deliveryCatalog = null): array
    {
        $isAdmin = $this->isAdmin();
        $stockMovements = $this->findStockMovementsForIntervention($intervention, $isAdmin);
        $deliveryPieces = [];
        if ($intervention->getType() === InterventionType::LIVRAISON_TONER) {
            $deliveryCatalog ??= $this->loadDeliveryCatalog([$intervention]);
            foreach ($this->parseDeliveryLines($intervention->getDescription()) as $line) {
                if (isset($deliveryCatalog[$line['reference']])) {
                    $deliveryPieces[] = $deliveryCatalog[$line['reference']];
                }
            }
        }

        return [
            'id' => $intervention->getId(),
            'type' => $intervention->getType()->value,
            'source' => $intervention->getSource()->value,
            'priorite' => $intervention->getPriorite()->value,
            'statut' => $intervention->getStatus()->value,
            'billingStatus' => $isAdmin ? $intervention->getBillingStatus()->value : null,
            'approvalStatus' => $intervention->getApprovalStatus()->value,
            'archived' => $intervention->isArchived(),
            'title' => $intervention->getTitle(),
            'description' => $intervention->getDescription(),
            'notesTech' => $intervention->getNotesTech(),
            'interventionDurationMinutes' => $isAdmin ? $intervention->getInterventionDurationMinutes() : null,
            'interventionLaborCostHt' => $isAdmin ? $intervention->getInterventionLaborCostHt() : null,
            'interventionPartsCostHt' => $isAdmin ? $intervention->getInterventionPartsCostHt() : null,
            'interventionTravelCostHt' => $isAdmin ? $intervention->getInterventionTravelCostHt() : null,
            'interventionTotalCostHt' => $isAdmin ? $intervention->getInterventionTotalCostHt() : null,
            'interventionBillingNotes' => $isAdmin ? $intervention->getInterventionBillingNotes() : null,
            'site' => [
                'id' => $intervention->getSite()->getId(),
                'nom' => $intervention->getSite()->getNom(),
                'isHidden' => $isAdmin ? $intervention->getSite()->isHidden() : null,
            ],
            'imprimante' => $intervention->getImprimante() ? [
                'id' => $intervention->getImprimante()?->getId(),
                'numeroSerie' => $intervention->getImprimante()?->getNumeroSerie(),
                'modele' => $intervention->getImprimante()?->getModeleNom(),
            ] : null,
            'createdBy' => [
                'id' => $intervention->getCreatedBy()->getId(),
                'email' => $isAdmin ? $intervention->getCreatedBy()->getEmail() : null,
                'firstName' => $intervention->getCreatedBy()->getFirstName(),
                'lastName' => $intervention->getCreatedBy()->getLastName(),
            ],
            'assignedTo' => $intervention->getAssignedTo() ? [
                'id' => $intervention->getAssignedTo()?->getId(),
                'email' => $isAdmin ? $intervention->getAssignedTo()?->getEmail() : null,
                'firstName' => $intervention->getAssignedTo()?->getFirstName(),
                'lastName' => $intervention->getAssignedTo()?->getLastName(),
            ] : null,
            'approvedBy' => $intervention->getApprovedBy() ? [
                'id' => $intervention->getApprovedBy()?->getId(),
                'email' => $isAdmin ? $intervention->getApprovedBy()?->getEmail() : null,
                'firstName' => $intervention->getApprovedBy()?->getFirstName(),
                'lastName' => $intervention->getApprovedBy()?->getLastName(),
            ] : null,
            'approvalNote' => $intervention->getApprovalNote(),
            'sourceAlerteId' => $intervention->getSourceAlerte()?->getId(),
            'startedAt' => $intervention->getStartedAt()?->format(\DateTimeInterface::ATOM),
            'closedAt' => $intervention->getClosedAt()?->format(\DateTimeInterface::ATOM),
            'submittedAt' => $intervention->getSubmittedAt()?->format(\DateTimeInterface::ATOM),
            'approvedAt' => $intervention->getApprovedAt()?->format(\DateTimeInterface::ATOM),
            'archivedAt' => $intervention->getArchivedAt()?->format(\DateTimeInterface::ATOM),
            'createdAt' => $intervention->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'updatedAt' => $intervention->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            'stockMovements' => array_map([$this, 'stockMovementToArray'], $stockMovements),
            'deliveryPieces' => $deliveryPieces,
        ];
    }

    /**
     * @return list<StockMovement>
     */
    private function findStockMovementsForIntervention(Intervention $intervention, bool $isAdmin): array
    {
        $qb = $this->em->getRepository(StockMovement::class)->createQueryBuilder('sm')
            ->addSelect('p', 'm')
            ->join('sm.piece', 'p')
            ->leftJoin('p.modeles', 'm')
            ->andWhere('sm.intervention = :intervention')
            ->setParameter('intervention', $intervention)
            ->orderBy('sm.createdAt', 'ASC')
            ->addOrderBy('sm.id', 'ASC');

        if (!$isAdmin) {
            $qb->andWhere('sm.stockScope = :stockScope')
                ->setParameter('stockScope', StockScope::TECH_VISIBLE->value);
        }

        return $qb->getQuery()->getResult();
    }

    private function stockMovementToArray(StockMovement $movement): array
    {
        $piece = $movement->getPiece();
        $user = $movement->getUser();
        $intervention = $movement->getIntervention();
        $isAdmin = $this->isAdmin();

        return [
            'id' => $movement->getId(),
            'movementType' => $movement->getMovementType()->value,
            'stockScope' => $movement->getStockScope()->value,
            'quantityDelta' => $movement->getQuantityDelta(),
            'quantityBefore' => $movement->getQuantityBefore(),
            'quantityAfter' => $movement->getQuantityAfter(),
            'reason' => $movement->getReason()->value,
            'commentaire' => $movement->getCommentaire(),
            'createdAt' => $movement->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'piece' => [
                'id' => $piece->getId(),
                'reference' => $piece->getReference(),
                'refBis' => $piece->getRefBis(),
                'libelle' => $piece->getLibelle(),
                'categorie' => $piece->getCategorie()->value,
                'variant' => $piece->getVariant()?->value,
                'nature' => $piece->getNature()?->value,
                'modeles' => array_map(static fn ($modele): array => [
                    'id' => $modele->getId(),
                    'nom' => $modele->getNom(),
                    'constructeur' => $modele->getConstructeur(),
                ], $piece->getModeles()->toArray()),
            ],
            'user' => [
                'id' => $user->getId(),
                'email' => $isAdmin ? $user->getEmail() : null,
                'firstName' => $user->getFirstName(),
                'lastName' => $user->getLastName(),
            ],
            'intervention' => $intervention ? [
                'id' => $intervention->getId(),
                'title' => $intervention->getTitle(),
                'statut' => $intervention->getStatus()->value,
            ] : null,
        ];
    }
}
