<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Enum\StockMovementReason;
use App\Entity\Enum\StockMovementType;
use App\Entity\Enum\StockScope;
use App\Entity\GeneralStockWriteReceipt;
use App\Entity\Intervention;
use App\Entity\Piece;
use App\Entity\Site;
use App\Entity\Stock;
use App\Entity\StockMovement;
use App\Entity\User;
use App\Service\OperationNotificationService;
use App\Service\SiteWriteService;
use App\Service\StockMutationService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api', name: 'api_')]
class StockController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StockMutationService $stockMutationService,
        private readonly OperationNotificationService $operationNotifications,
        private readonly SiteWriteService $siteWrites,
    ) {
    }

    #[Route('/stocks', name: 'stocks_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $stocks = $this->findStocksForCurrentUser($request->query->get('location') === 'general');
        $byPiece = [];
        foreach ($stocks as $s) {
            $piece = $s->getPiece();
            $pieceId = $piece->getId();
            if ($pieceId === null) {
                continue;
            }
            if (!isset($byPiece[$pieceId])) {
                $byPiece[$pieceId] = [
                    'piece' => $piece,
                    'quantiteStockGeneral' => 0,
                    'totalSitesClient' => 0,
                ];
            }
            if ($s->getSite() === null) {
                $byPiece[$pieceId]['quantiteStockGeneral'] += $s->getQuantite();
            } else {
                $byPiece[$pieceId]['totalSitesClient'] += $s->getQuantite();
            }
        }

        $result = [];
        $ref = trim((string) $request->query->get('ref', ''));
        $refBis = trim((string) $request->query->get('refBis', ''));
        $categorie = trim((string) $request->query->get('categorie', ''));
        $modeleId = $request->query->get('modeleId');
        $modeleId = is_numeric($modeleId) ? (int) $modeleId : null;
        foreach ($byPiece as $pieceId => $data) {
            $p = $data['piece'];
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
            $result[] = [
                'pieceId' => $pieceId,
                'reference' => $p->getReference(),
                'refBis' => $p->getRefBis(),
                'libelle' => $p->getLibelle(),
                'type' => $p->getTypeDisplay(),
                'categorie' => $p->getCategorie()->value,
                'variant' => $p->getVariant()?->value,
                'nature' => $p->getNature()?->value,
                'modeles' => $modeles,
                'quantiteStockGeneral' => $data['quantiteStockGeneral'],
                'totalSitesClient' => $data['totalSitesClient'],
            ];
        }
        usort($result, static fn ($a, $b) => strcmp($a['reference'], $b['reference']));

        $page = max(1, (int) $request->query->get('page', 1));
        $limit = max(1, min(100, (int) $request->query->get('limit', 30)));
        $total = count($result);
        $totalPages = (int) ceil($total / $limit);
        $offset = ($page - 1) * $limit;
        $paginatedResult = array_slice($result, $offset, $limit);

        return new JsonResponse([
            'data' => $paginatedResult,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => $totalPages,
            ],
        ], Response::HTTP_OK);
    }

    #[Route('/sites/{siteId}/stocks', name: 'stocks_upsert', requirements: ['siteId' => '\d+'], methods: ['PUT'])]
    public function upsert(int $siteId, Request $request): JsonResponse|Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'Non authentifie'], Response::HTTP_UNAUTHORIZED);
        }

        $site = $this->em->getRepository(Site::class)->find($siteId);
        if (!$site) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canAccessSite($site)) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }

        $body = json_decode($request->getContent(), true);
        if (!\is_array($body)) {
            return new JsonResponse(['error' => 'Saisie de stock invalide'], Response::HTTP_BAD_REQUEST);
        }

        $scope = $this->resolveScopeFromRequest($body);
        if (!$this->canManageScope($scope)) {
            return new JsonResponse(['error' => 'Acces refuse pour cette portee de stock'], Response::HTTP_FORBIDDEN);
        }

        $batch = array_key_exists('items', $body);
        $items = $batch ? $body['items'] : [$body];
        if (!\is_array($items) || !array_is_list($items) || $items === []) {
            return new JsonResponse(['error' => 'Au moins une pièce est requise'], Response::HTTP_BAD_REQUEST);
        }

        $changesByPiece = [];
        foreach ($items as $item) {
            if (!\is_array($item) || !isset($item['pieceId']) || !array_key_exists('quantite', $item)) {
                return new JsonResponse(['error' => 'pieceId et quantite sont requis'], Response::HTTP_BAD_REQUEST);
            }
            $pieceId = (int) $item['pieceId'];
            if (isset($changesByPiece[$pieceId])) {
                return new JsonResponse(['error' => 'Chaque pièce doit apparaître une seule fois'], Response::HTTP_BAD_REQUEST);
            }
            $piece = $this->em->getRepository(Piece::class)->find($pieceId);
            if (!$piece) {
                return new JsonResponse(['error' => 'Piece non trouvee'], Response::HTTP_NOT_FOUND);
            }
            if (!$this->canUsePieceOnSite($site, $piece, $scope)) {
                return new JsonResponse(['error' => 'Piece non compatible avec les modeles du site'], Response::HTTP_BAD_REQUEST);
            }

            $changesByPiece[$pieceId] = [$piece, (int) $item['quantite']];
        }

        $movements = [];
        foreach ($changesByPiece as [$piece, $quantity]) {
            $movements[] = $this->stockMutationService->recordInventory($piece, $site, $quantity, $user, $scope);
        }
        $corrections = [];
        if ($scope === StockScope::TECH_VISIBLE && ($body['context'] ?? null) !== 'delivery') {
            $corrections = array_values(array_filter(
                $movements,
                static fn (StockMovement $movement): bool => $movement->getQuantityDelta() !== 0,
            ));
        }
        $this->saveStockOperation('stock', $site, $corrections);

        $stocks = array_map(fn (StockMovement $movement) => $this->stockToArray($movement->getStock()), $movements);

        return new JsonResponse($batch ? $stocks : $stocks[0], Response::HTTP_OK);
    }

    #[Route('/sites/{siteId}/stock-movements', name: 'stock_movements_list', requirements: ['siteId' => '\d+'], methods: ['GET'])]
    public function listMovements(int $siteId, Request $request): JsonResponse|Response
    {
        $site = $this->em->getRepository(Site::class)->find($siteId);
        if (!$site) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canAccessSite($site)) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }

        $qb = $this->em->getRepository(StockMovement::class)->createQueryBuilder('movement')
            ->leftJoin('movement.piece', 'piece')
            ->leftJoin('movement.user', 'user')
            ->leftJoin('movement.intervention', 'intervention')
            ->andWhere('movement.site = :site')
            ->setParameter('site', $site)
            ->orderBy('movement.createdAt', 'DESC')
            ->addOrderBy('movement.id', 'DESC');

        if (!$this->isAdmin()) {
            $qb->andWhere('movement.stockScope = :scope')
                ->setParameter('scope', StockScope::TECH_VISIBLE);
        } else {
            $scope = $this->resolveScopeFromRequest(['scope' => $request->query->get('scope')]);
            if ($request->query->has('scope')) {
                $qb->andWhere('movement.stockScope = :scope')
                    ->setParameter('scope', $scope);
            }
        }

        $pieceId = $request->query->get('pieceId');
        if (is_numeric($pieceId)) {
            $qb->andWhere('IDENTITY(movement.piece) = :pieceId')
                ->setParameter('pieceId', (int) $pieceId);
        }

        $reason = StockMovementReason::tryFrom((string) $request->query->get('reason', ''));
        if ($reason) {
            $qb->andWhere('movement.reason = :reason')
                ->setParameter('reason', $reason);
        }

        $movementType = StockMovementType::tryFrom((string) $request->query->get('movementType', ''));
        if ($movementType) {
            $qb->andWhere('movement.movementType = :movementType')
                ->setParameter('movementType', $movementType);
        }

        $limit = max(1, min(5000, (int) $request->query->get('limit', 20)));
        $qb->setMaxResults($limit);

        return new JsonResponse(array_map(
            [$this, 'stockMovementToArray'],
            $qb->getQuery()->getResult(),
        ), Response::HTTP_OK);
    }

    #[Route('/sites/{siteId}/stock-movements', name: 'stock_movements_create', requirements: ['siteId' => '\d+'], methods: ['POST'])]
    public function createMovement(int $siteId, Request $request): JsonResponse|Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'Non authentifie'], Response::HTTP_UNAUTHORIZED);
        }

        $site = $this->em->getRepository(Site::class)->find($siteId);
        if (!$site) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canAccessSite($site)) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }

        $body = json_decode($request->getContent(), true);
        if (!\is_array($body) || !isset($body['pieceId']) || !array_key_exists('quantityDelta', $body)) {
            return new JsonResponse(['error' => 'Body attendu: { "pieceId": number, "quantityDelta": number }'], Response::HTTP_BAD_REQUEST);
        }

        $notificationId = null;
        $response = $this->siteWrites->execute(
            $site,
            $user,
            $request,
            'stock-movement',
            function () use ($site, $user, $body, &$notificationId): JsonResponse {
                return $this->createMovementForSite($site, $user, $body, $notificationId);
            },
            fn (int $id): JsonResponse => $this->replayMovement($id, $site, $user),
        );
        $this->operationNotifications->deliver($notificationId);

        return $response;
    }

    private function createMovementForSite(Site $site, User $user, array $body, ?int &$notificationId): JsonResponse
    {
        $piece = $this->em->getRepository(Piece::class)->find((int) $body['pieceId']);
        if (!$piece) {
            return new JsonResponse(['error' => 'Piece non trouvee'], Response::HTTP_NOT_FOUND);
        }

        $scope = $this->resolveScopeFromRequest($body);
        if (!$this->canManageScope($scope)) {
            return new JsonResponse(['error' => 'Acces refuse pour cette portee de stock'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->canUsePieceOnSite($site, $piece, $scope)) {
            return new JsonResponse(['error' => 'Piece non compatible avec les modeles du site'], Response::HTTP_BAD_REQUEST);
        }

        $reason = $this->resolveReasonFromRequest($body);
        if ($reason === null) {
            return new JsonResponse(['error' => 'Motif de mouvement invalide'], Response::HTTP_BAD_REQUEST);
        }

        $quantityDelta = filter_var($body['quantityDelta'], FILTER_VALIDATE_INT);
        if (!\is_int($quantityDelta) || $quantityDelta === 0) {
            return new JsonResponse(['error' => 'quantityDelta doit etre un entier non nul'], Response::HTTP_BAD_REQUEST);
        }

        $commentaire = isset($body['commentaire']) ? trim((string) $body['commentaire']) : null;
        $intervention = $this->resolveInterventionFromRequest($body);
        if (\array_key_exists('interventionId', $body) && $body['interventionId'] && !$intervention) {
            return new JsonResponse(['error' => 'Intervention introuvable'], Response::HTTP_NOT_FOUND);
        }
        if ($intervention && $intervention->getSite()->getId() !== $site->getId()) {
            return new JsonResponse(['error' => 'Intervention non liee a ce site'], Response::HTTP_BAD_REQUEST);
        }
        if ($intervention && !$this->canAccessIntervention($intervention)) {
            return new JsonResponse(['error' => 'Acces refuse'], Response::HTTP_FORBIDDEN);
        }

        try {
            $movement = $this->stockMutationService->applyMovement(
                $piece,
                $site,
                $quantityDelta,
                $user,
                $scope,
                $reason,
                $commentaire !== '' ? $commentaire : null,
                $intervention,
            );
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $notificationType = null;
        if ($scope === StockScope::TECH_VISIBLE && $intervention === null) {
            if ($reason === StockMovementReason::LIVRAISON && $quantityDelta > 0) {
                $notificationType = 'delivery';
            } elseif (
                \in_array($reason, [StockMovementReason::INVENTAIRE, StockMovementReason::CORRECTION], true)
                && ($body['context'] ?? null) !== 'delivery'
            ) {
                $notificationType = 'stock';
            }
        }
        $this->em->flush();
        if ($notificationType !== null) {
            $notificationId = $this->recordStockOperation($notificationType, $site, [$movement]);
        }

        return $this->movementResponse($movement, Response::HTTP_CREATED);
    }

    private function replayMovement(int $id, Site $site, User $actor): JsonResponse
    {
        $movement = $this->em->find(StockMovement::class, $id);
        if (!$movement
            || $movement->getSite()?->getId() !== $site->getId()
            || $movement->getUser()->getId() !== $actor->getId()
            || !$this->canManageScope($movement->getStockScope())
        ) {
            return new JsonResponse(['error' => 'Mouvement non disponible'], Response::HTTP_NOT_FOUND);
        }

        $intervention = $movement->getIntervention();
        if ($intervention && !$this->canAccessIntervention($intervention)) {
            return new JsonResponse(['error' => 'Acces refuse'], Response::HTTP_FORBIDDEN);
        }

        return $this->movementResponse($movement, Response::HTTP_OK);
    }

    private function movementResponse(StockMovement $movement, int $status): JsonResponse
    {
        $stock = $movement->getStock();
        return new JsonResponse([
            'movement' => $this->stockMovementToArray($movement),
            'stock' => $stock ? $this->stockToArray($stock) : null,
            'stockNeedsReconciliation' => $stock !== null && $stock->getQuantite() < 0,
        ], $status);
    }

    #[Route('/stocks/general/movements', name: 'stocks_move_general', methods: ['POST'])]
    public function moveGeneral(Request $request): JsonResponse
    {
        $actor = $this->getUser();
        if (!$actor instanceof User) {
            return new JsonResponse(['error' => 'Non authentifie'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->isAdmin() && !$this->isGranted(User::ROLE_TECH)) {
            return new JsonResponse(['error' => 'Acces refuse au stock general'], Response::HTTP_FORBIDDEN);
        }

        $body = json_decode($request->getContent(), true);
        $pieceId = $body['pieceId'] ?? null;
        $delta = $body['quantityDelta'] ?? null;
        if (!\is_int($pieceId) || $pieceId < 1 || !\is_int($delta) || $delta === 0 || $delta < -2147483648 || $delta > 2147483647) {
            return new JsonResponse(['error' => 'pieceId et quantityDelta doivent etre des entiers valides'], Response::HTTP_BAD_REQUEST);
        }
        if (isset($body['scope']) && $body['scope'] !== StockScope::TECH_VISIBLE->value) {
            return new JsonResponse(['error' => 'Seul le stock general visible peut etre modifie'], Response::HTTP_FORBIDDEN);
        }

        $key = strtolower($request->headers->get('Idempotency-Key', ''));
        if (!preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $key)) {
            return new JsonResponse(['error' => 'Idempotency-Key doit etre un UUID'], Response::HTTP_BAD_REQUEST);
        }

        return $this->em->getConnection()->transactional(function () use ($actor, $pieceId, $delta, $key): JsonResponse {
            // Serialize attempts by actor and concurrent writes by piece, including creation of the first stock row.
            $this->em->lock($actor, LockMode::PESSIMISTIC_WRITE);
            $piece = $this->em->find(Piece::class, $pieceId, LockMode::PESSIMISTIC_WRITE);
            $receipt = $this->em->find(GeneralStockWriteReceipt::class, ['actor' => $actor, 'requestKey' => $key]);
            if ($receipt instanceof GeneralStockWriteReceipt) {
                if ($receipt->pieceId !== $pieceId || $receipt->quantityDelta !== $delta) {
                    return new JsonResponse(['error' => 'Cette cle correspond deja a un autre mouvement'], Response::HTTP_CONFLICT);
                }

                $movement = $this->em->find(StockMovement::class, $receipt->movementId);
                if (!$movement instanceof StockMovement) {
                    return new JsonResponse(['error' => 'Mouvement non disponible'], Response::HTTP_NOT_FOUND);
                }

                return $this->movementResponse($movement, Response::HTTP_OK);
            }
            if (!$piece instanceof Piece) {
                return new JsonResponse(['error' => 'Piece non trouvee'], Response::HTTP_NOT_FOUND);
            }

            $stock = $this->em->getRepository(Stock::class)->findOneBy([
                'piece' => $piece,
                'site' => null,
                'scope' => StockScope::TECH_VISIBLE,
            ]);
            $balance = ($stock?->getQuantite() ?? 0) + $delta;
            if ($balance < -2147483648 || $balance > 2147483647) {
                return new JsonResponse(['error' => 'Le solde depasse la plage autorisee'], Response::HTTP_BAD_REQUEST);
            }

            $movement = $this->stockMutationService->applyMovement($piece, null, $delta, $actor);
            $this->em->flush();
            $this->em->persist(new GeneralStockWriteReceipt($actor, $key, $pieceId, $delta, $movement->getId()));
            $this->em->flush();

            return $this->movementResponse($movement, Response::HTTP_CREATED);
        });
    }

    #[Route('/stocks/general', name: 'stocks_upsert_general', methods: ['PUT'])]
    public function upsertGeneral(Request $request): JsonResponse|Response
    {
        if (!$this->isGranted(User::PERM_PIECES)) {
            return new JsonResponse(['error' => 'Droit Pieces & stocks globaux requis'], Response::HTTP_FORBIDDEN);
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'Non authentifie'], Response::HTTP_UNAUTHORIZED);
        }

        $body = json_decode($request->getContent(), true);
        if (!\is_array($body) || !isset($body['pieceId']) || !array_key_exists('quantite', $body)) {
            return new JsonResponse(['error' => 'Body attendu: { "pieceId": number, "quantite": number }'], Response::HTTP_BAD_REQUEST);
        }

        $piece = $this->em->getRepository(Piece::class)->find((int) $body['pieceId']);
        if (!$piece) {
            return new JsonResponse(['error' => 'Piece non trouvee'], Response::HTTP_NOT_FOUND);
        }

        $scope = $this->resolveScopeFromRequest($body);
        if (!$this->canManageScope($scope)) {
            return new JsonResponse(['error' => 'Acces refuse pour cette portee de stock'], Response::HTTP_FORBIDDEN);
        }

        $stock = $this->stockMutationService->upsertStock(
            $piece,
            null,
            (int) $body['quantite'],
            $user,
            $scope,
            StockMovementReason::REAPPRO
        );

        $this->em->flush();

        return new JsonResponse($this->stockToArray($stock), Response::HTTP_OK);
    }

    #[Route('/stocks/general/{pieceId}', name: 'stocks_delete_general', requirements: ['pieceId' => '\d+'], methods: ['DELETE'])]
    public function deleteGeneral(int $pieceId, Request $request): JsonResponse|Response
    {
        if (!$this->isGranted(User::PERM_PIECES)) {
            return new JsonResponse(['error' => 'Droit Pieces & stocks globaux requis'], Response::HTTP_FORBIDDEN);
        }

        $scope = $this->resolveScopeFromRequest(['scope' => $request->query->get('scope')]);
        if (!$this->canManageScope($scope)) {
            return new JsonResponse(['error' => 'Acces refuse pour cette portee de stock'], Response::HTTP_FORBIDDEN);
        }

        $piece = $this->em->getRepository(Piece::class)->find($pieceId);
        if (!$piece) {
            return new JsonResponse(['error' => 'Piece non trouvee'], Response::HTTP_NOT_FOUND);
        }

        $stock = $this->em->getRepository(Stock::class)->findOneBy([
            'piece' => $piece,
            'site' => null,
            'scope' => $scope,
        ]);
        if ($stock) {
            $this->em->remove($stock);
            $this->em->flush();
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/sites/{siteId}/stocks/{pieceId}', name: 'stocks_delete', requirements: ['siteId' => '\d+', 'pieceId' => '\d+'], methods: ['DELETE'])]
    public function delete(int $siteId, int $pieceId, Request $request): JsonResponse|Response
    {
        $scope = $this->resolveScopeFromRequest(['scope' => $request->query->get('scope')]);
        if (!$this->canManageScope($scope)) {
            return new JsonResponse(['error' => 'Acces refuse pour cette portee de stock'], Response::HTTP_FORBIDDEN);
        }

        $site = $this->em->getRepository(Site::class)->find($siteId);
        if (!$site) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canAccessSite($site)) {
            return new JsonResponse(['error' => 'Site non trouve'], Response::HTTP_NOT_FOUND);
        }

        $piece = $this->em->getRepository(Piece::class)->find($pieceId);
        if (!$piece) {
            return new JsonResponse(['error' => 'Piece non trouvee'], Response::HTTP_NOT_FOUND);
        }

        $stock = $this->em->getRepository(Stock::class)->findOneBy([
            'piece' => $piece,
            'site' => $site,
            'scope' => $scope,
        ]);
        if ($stock) {
            $this->em->remove($stock);
            $this->em->flush();
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /** @param list<StockMovement> $movements */
    private function saveStockOperation(?string $type, Site $site, array $movements): void
    {
        if ($type === null || $movements === []) {
            $this->em->flush();
            return;
        }

        $id = $this->em->getConnection()->transactional(function () use ($type, $site, $movements): ?int {
            $this->em->flush();

            return $this->recordStockOperation($type, $site, $movements);
        });
        $this->operationNotifications->deliver($id);
    }

    /** @param non-empty-list<StockMovement> $movements */
    private function recordStockOperation(string $type, Site $site, array $movements): ?int
    {
        $first = $movements[0];
        $actor = $first->getUser();
        $lines = [
            sprintf('Référence : #%d', $first->getId()),
            'Date : ' . $first->getCreatedAt()->format('d/m/Y H:i'),
            'Auteur : ' . trim($actor->getFirstName() . ' ' . $actor->getLastName()),
            '',
        ];

        foreach ($movements as $movement) {
            $piece = $movement->getPiece();
            $quantity = $type === 'delivery'
                ? sprintf('%d livré(s)', $movement->getQuantityDelta())
                : sprintf('%d → %d', $movement->getQuantityBefore(), $movement->getQuantityAfter());
            $lines[] = sprintf('%s - %s : %s', $piece->getReference(), $piece->getLibelle(), $quantity);
        }

        return $this->operationNotifications->record($type, $site, 'stock-movement-' . $first->getId(), $lines);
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

    private function stockToArray(Stock $stock): array
    {
        $piece = $stock->getPiece();
        return [
            'id' => $stock->getId(),
            'pieceId' => $piece->getId(),
            'pieceReference' => $piece->getReference(),
            'pieceRefBis' => $piece->getRefBis(),
            'pieceLibelle' => $piece->getLibelle(),
            'pieceType' => $piece->getTypeDisplay(),
            'categorie' => $piece->getCategorie()->value,
            'variant' => $piece->getVariant()?->value,
            'nature' => $piece->getNature()?->value,
            'quantite' => $stock->getQuantite(),
            'stockNeedsReconciliation' => $stock->getQuantite() < 0,
            'siteId' => $stock->getSite()?->getId(),
            'scope' => $stock->getScope()->value,
            'dateReference' => $stock->getDateReference()?->format('Y-m-d'),
            'updatedAt' => $stock->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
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

    /**
     * @return list<Stock>
     */
    private function findStocksForCurrentUser(bool $generalOnly): array
    {
        if ($generalOnly) {
            $criteria = ['site' => null];
            if (!$this->isAdmin()) {
                $criteria['scope'] = StockScope::TECH_VISIBLE;
            }

            return $this->em->getRepository(Stock::class)->findBy($criteria, ['id' => 'ASC']);
        }

        if ($this->isAdmin()) {
            return $this->em->getRepository(Stock::class)->findBy([], ['id' => 'ASC']);
        }

        return $this->em->getRepository(Stock::class)
            ->createQueryBuilder('stock')
            ->leftJoin('stock.site', 'site')
            ->andWhere('stock.scope = :scope')
            ->andWhere('site.id IS NULL OR site.isHidden = false')
            ->setParameter('scope', StockScope::TECH_VISIBLE)
            ->orderBy('stock.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    private function resolveScopeFromRequest(array $body): StockScope
    {
        $raw = isset($body['scope']) && $body['scope'] !== null
            ? (string) $body['scope']
            : StockScope::TECH_VISIBLE->value;

        return StockScope::tryFrom($raw) ?? StockScope::TECH_VISIBLE;
    }

    private function canManageScope(StockScope $scope): bool
    {
        if ($scope === StockScope::ADMIN_ONLY) {
            return $this->isAdmin();
        }

        return true;
    }

    private function resolveReasonFromRequest(array $body): ?StockMovementReason
    {
        if (!isset($body['reason']) || $body['reason'] === null || $body['reason'] === '') {
            return StockMovementReason::CORRECTION;
        }

        return StockMovementReason::tryFrom((string) $body['reason']);
    }

    private function resolveInterventionFromRequest(array $body): ?Intervention
    {
        if (!isset($body['interventionId']) || !$body['interventionId']) {
            return null;
        }

        return $this->em->getRepository(Intervention::class)->find((int) $body['interventionId']);
    }

    private function canUsePieceOnSite(Site $site, Piece $piece, StockScope $scope): bool
    {
        if ($site->getId() === null || $piece->getId() === null) {
            return false;
        }

        $existingStock = $this->em->getRepository(Stock::class)->findOneBy([
            'site' => $site,
            'piece' => $piece,
            'scope' => $scope,
        ]);
        if ($existingStock) {
            return true;
        }

        foreach ($site->getImprimantes() as $imprimante) {
            $modele = $imprimante->getModele();
            if (!$modele) {
                continue;
            }

            foreach ($modele->getPieces() as $modelePiece) {
                if ($modelePiece->getId() === $piece->getId()) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isAdmin(): bool
    {
        return $this->isGranted(User::ROLE_ADMIN) || $this->isGranted(User::ROLE_SUPER_ADMIN);
    }

    private function canAccessSite(Site $site): bool
    {
        if ($site->isHidden() && !$this->isAdmin()) {
            return false;
        }

        return true;
    }

    private function canAccessIntervention(Intervention $intervention): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        return !$intervention->isArchived() && !$intervention->getSite()->isHidden();
    }
}
