<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Enum\CategoriePiece;
use App\Entity\Enum\StockScope;
use App\Entity\Imprimante;
use App\Entity\Modele;
use App\Entity\OperationNotification;
use App\Entity\Piece;
use App\Entity\RapportImprimante;
use App\Entity\Site;
use App\Entity\Stock;
use App\Entity\StockMovement;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class OperationNotificationTriggerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->entityManager();
        self::assertSame('pdo_sqlite', $em->getConnection()->getParams()['driver']);
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        foreach (['admin' => User::ROLE_ADMIN, 'tech' => User::ROLE_TECH] as $token => $role) {
            $em->persist((new User())
                ->setEmail($token . '@notification.test')
                ->setPassword('unused')
                ->setFirstName('Camille')
                ->setLastName('Martin')
                ->setRoles([$role])
                ->setApiToken($token)
                ->setApiTokenExpiresAt(new \DateTimeImmutable('+1 day')));
        }
        $em->flush();
    }

    public function testInterventionCompletionCreatesOneReportAndOrdinaryUpdatesDoNotResend(): void
    {
        [$site, $piece, , $printer] = $this->createSite();
        $em = $this->entityManager();
        $managedPrinter = $em->find(Imprimante::class, $printer->getId());
        foreach (['2026-11-25 08:00' => '12500', '2026-11-24 08:00' => '12000'] as $scanDate => $counter) {
            $em->persist((new RapportImprimante())
                ->setImprimante($managedPrinter)
                ->setLastScanDate(new \DateTimeImmutable($scanDate))
                ->setMonoLifeCount($counter)
                ->setColorLifeCount('0'));
        }
        $em->flush();
        $created = $this->requestJson('POST', '/api/interventions', [
            'siteId' => $site->getId(),
            'imprimanteId' => $printer->getId(),
            'type' => 'DEPANNAGE',
            'title' => 'Dépannage imprimante',
            'description' => 'Nettoyage des rouleaux.',
        ]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([], $this->notifications());

        $this->requestJson('POST', '/api/sites/' . $site->getId() . '/stock-movements', [
            'pieceId' => $piece->getId(),
            'quantityDelta' => -1,
            'reason' => 'DEPANNAGE',
            'interventionId' => $created['id'],
        ]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([], $this->notifications());

        $url = '/api/interventions/' . $created['id'];
        $this->requestJson('PATCH', $url, ['statut' => 'TERMINEE']);
        self::assertResponseStatusCodeSame(200);
        $this->requestJson('PATCH', $url, ['title' => 'Titre corrigé']);
        self::assertResponseStatusCodeSame(200);
        $this->requestJson('POST', $url . '/submit', []);
        self::assertResponseStatusCodeSame(200);

        $reports = $this->notifications();
        self::assertCount(1, $reports);
        self::assertSame('intervention', $reports[0]->type);
        self::assertSame('unconfigured', $reports[0]->status);
        self::assertStringContainsString('Nettoyage des rouleaux.', $reports[0]->body);
        self::assertStringContainsString('Toner noir', $reports[0]->body);
        self::assertStringContainsString('relevé du 25/11/2026 08:00', $reports[0]->body);
        self::assertStringContainsString('Total noir et blanc : 12500', $reports[0]->body);
        self::assertStringContainsString('Total couleur : 0', $reports[0]->body);
        self::assertStringNotContainsString('12000', $reports[0]->body);
        $reportId = $reports[0]->id;
        $siteDocuments = '/api/sites/' . $site->getId() . '/operation-notifications';
        $interventionDocuments = $url . '/operation-notifications';
        $pdf = '/api/operation-notifications/' . $reportId . '/pdf';
        self::assertSame([$reportId], array_column($this->requestJson('GET', $siteDocuments, []), 'id'));
        self::assertSame([$reportId], array_column($this->requestJson('GET', $interventionDocuments, []), 'id'));

        $this->client->request('GET', $pdf, server: ['HTTP_AUTHORIZATION' => 'Bearer tech']);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        $this->requestJson('PATCH', $url, ['archived' => true], 'admin');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->requestJson('GET', $siteDocuments, []));
        $this->requestJson('GET', $interventionDocuments, []);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $pdf, server: ['HTTP_AUTHORIZATION' => 'Bearer tech']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $pdf, server: ['HTTP_AUTHORIZATION' => 'Bearer admin']);
        self::assertResponseStatusCodeSame(200);
    }

    public function testInventoryBatchAndDeliveryEachCreateExactlyOneReport(): void
    {
        [$site, $black, $cyan] = $this->createSite();
        $stocks = '/api/sites/' . $site->getId() . '/stocks';
        $this->requestJson('PUT', $stocks, ['pieceId' => $black->getId(), 'quantite' => 4, 'context' => 'delivery']);
        self::assertResponseStatusCodeSame(200);
        $this->requestJson('PUT', $stocks, ['pieceId' => $black->getId(), 'quantite' => 100, 'scope' => 'ADMIN_ONLY'], 'admin');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->notifications());
        self::assertSame(2, $this->entityManager()->getRepository(StockMovement::class)->count([]));

        $updated = $this->requestJson('PUT', $stocks, ['items' => [
            ['pieceId' => $black->getId(), 'quantite' => 5],
            ['pieceId' => $cyan->getId(), 'quantite' => 3],
        ]]);
        self::assertResponseStatusCodeSame(200);
        self::assertCount(2, $updated);

        $this->requestJson('PUT', $stocks, ['pieceId' => $black->getId(), 'quantite' => 5]);
        self::assertResponseStatusCodeSame(200);

        $this->requestJson('POST', '/api/interventions', [
            'siteId' => $site->getId(),
            'type' => 'LIVRAISON_TONER',
            'statut' => 'TERMINEE',
            'description' => '- ' . $black->getReference() . ' : 2',
        ]);
        self::assertResponseStatusCodeSame(201);
        $reports = $this->notifications();
        self::assertSame(['stock', 'delivery'], array_column($reports, 'type'));
        self::assertStringContainsString('Toner noir : 4 → 5', $reports[0]->body);
        self::assertStringContainsString('Toner cyan : 0 → 3', $reports[0]->body);
        self::assertStringNotContainsString('100', $reports[0]->body);
        self::assertStringContainsString('Toner noir : 2', $reports[1]->body);
        self::assertSame(6, $this->entityManager()->getRepository(StockMovement::class)->count([]));
    }

    /** @return array{Site, Piece, Piece, Imprimante} */
    private function createSite(): array
    {
        $site = (new Site())->setNom('Atelier');
        $black = (new Piece())->setReference('ABC-N')->setLibelle('Toner noir')->setCategorie(CategoriePiece::TONER);
        $cyan = (new Piece())->setReference('ABC-C')->setLibelle('Toner cyan')->setCategorie(CategoriePiece::TONER);
        $model = (new Modele())->setNom('OM-100')->addPiece($black)->addPiece($cyan);
        $printer = (new Imprimante())->setSite($site)->setModele($model)->setNumeroSerie('SN-123');
        $em = $this->entityManager();
        foreach ([$site, $black, $cyan, $model, $printer] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $em->clear();

        return [$site, $black, $cyan, $printer];
    }

    public function testMobileRetryKeepsOneInterventionAndOneNegativeStockMovement(): void
    {
        [$site, $piece] = $this->createSite();
        $interventionInput = [
            'siteId' => $site->getId(),
            'type' => 'DEPANNAGE',
            'title' => 'Intervention hors ligne',
        ];
        $interventionKey = '9bedd581-e879-4cea-b23c-7f059ab7d589';
        $created = $this->requestJson('POST', '/api/interventions', $interventionInput, requestKey: $interventionKey);
        self::assertResponseStatusCodeSame(201);
        $replayed = $this->requestJson('POST', '/api/interventions', $interventionInput, requestKey: $interventionKey);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($created['id'], $replayed['id']);

        $url = '/api/sites/' . $site->getId() . '/stock-movements';
        $movementInput = [
            'pieceId' => $piece->getId(),
            'quantityDelta' => -1,
            'reason' => 'DEPANNAGE',
            'interventionId' => $created['id'],
        ];
        $movementKey = '73dff2d7-5e86-4551-81cb-df418130851c';
        $movement = $this->requestJson('POST', $url, $movementInput, requestKey: $movementKey);
        self::assertResponseStatusCodeSame(201);
        self::assertTrue($movement['stockNeedsReconciliation']);
        self::assertSame(-1, $movement['stock']['quantite']);

        $replayed = $this->requestJson('POST', $url, $movementInput, requestKey: $movementKey);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($movement['movement']['id'], $replayed['movement']['id']);
        self::assertSame(-1, $replayed['stock']['quantite']);

        $movementInput['quantityDelta'] = -2;
        $this->requestJson('POST', $url, $movementInput, requestKey: $movementKey);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(1, $this->entityManager()->getRepository(StockMovement::class)->count([]));
    }

    public function testGeneralStockShowsOnlyAllowedWarehouseRows(): void
    {
        [$site, $black, $cyan] = $this->createSite();
        $em = $this->entityManager();
        $site = $em->find(Site::class, $site->getId());
        $black = $em->find(Piece::class, $black->getId());
        $cyan = $em->find(Piece::class, $cyan->getId());
        $siteOnly = (new Piece())->setReference('SITE')->setLibelle('Toner site')->setCategorie(CategoriePiece::TONER);
        $adminOnly = (new Piece())->setReference('HIDDEN')->setLibelle('Toner réserve')->setCategorie(CategoriePiece::TONER);
        $em->persist($siteOnly);
        $em->persist($adminOnly);
        foreach ([
            (new Stock())->setPiece($black)->setQuantite(-2),
            (new Stock())->setPiece($cyan)->setQuantite(0),
            (new Stock())->setPiece($black)->setSite($site)->setQuantite(5),
            (new Stock())->setPiece($siteOnly)->setSite($site)->setQuantite(8),
            (new Stock())->setPiece($adminOnly)->setQuantite(17)->setScope(StockScope::ADMIN_ONLY),
        ] as $stock) {
            $em->persist($stock);
        }
        $em->flush();

        $response = $this->requestJson('GET', '/api/stocks?location=general&limit=1', []);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $response['pagination']['total']);
        self::assertSame(2, $response['pagination']['totalPages']);
        self::assertSame('ABC-C', $response['data'][0]['reference']);
        self::assertSame(0, $response['data'][0]['quantiteStockGeneral']);

        $response = $this->requestJson('GET', '/api/stocks?location=general&limit=1&page=2', []);
        self::assertResponseIsSuccessful();
        self::assertSame('ABC-N', $response['data'][0]['reference']);
        self::assertSame(-2, $response['data'][0]['quantiteStockGeneral']);
        self::assertSame(0, $response['data'][0]['totalSitesClient']);

        $response = $this->requestJson('GET', '/api/stocks', []);
        self::assertResponseIsSuccessful();
        self::assertSame(['ABC-C', 'ABC-N', 'SITE'], array_column($response['data'], 'reference'));
        self::assertSame(5, $response['data'][1]['totalSitesClient']);

        $response = $this->requestJson('GET', '/api/stocks?location=general', [], 'admin');
        self::assertResponseIsSuccessful();
        self::assertSame(['ABC-C', 'ABC-N', 'HIDDEN'], array_column($response['data'], 'reference'));
    }

    public function testGeneralStockMovementsAreAuditedAndIdempotent(): void
    {
        [$site, $piece] = $this->createSite();
        $em = $this->entityManager();
        $site = $em->find(Site::class, $site->getId());
        $piece = $em->find(Piece::class, $piece->getId());
        $em->persist((new Stock())->setPiece($piece)->setSite($site)->setQuantite(8));
        $em->persist((new Stock())->setPiece($piece)->setScope(StockScope::ADMIN_ONLY)->setQuantite(17));
        $em->flush();
        $pieceId = $piece->getId();

        $url = '/api/stocks/general/movements';
        $entryKey = '9bedd581-e879-4cea-b23c-7f059ab7d589';
        $exitKey = '73dff2d7-5e86-4551-81cb-df418130851c';
        $input = ['pieceId' => $pieceId, 'quantityDelta' => 3];
        $this->requestJson('POST', $url, $input);
        self::assertResponseStatusCodeSame(400);
        $this->requestJson('POST', $url, $input + ['scope' => 'ADMIN_ONLY'], requestKey: $entryKey);
        self::assertResponseStatusCodeSame(403);

        $entry = $this->requestJson('POST', $url, $input, requestKey: $entryKey);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('ENTREE', $entry['movement']['movementType']);
        self::assertSame(0, $entry['movement']['quantityBefore']);
        self::assertSame(3, $entry['stock']['quantite']);
        self::assertNull($entry['stock']['siteId']);

        $input['quantityDelta'] = -5;
        $exit = $this->requestJson('POST', $url, $input, requestKey: $exitKey);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('SORTIE', $exit['movement']['movementType']);
        self::assertSame(3, $exit['movement']['quantityBefore']);
        self::assertSame(-2, $exit['stock']['quantite']);
        self::assertTrue($exit['stockNeedsReconciliation']);

        $replay = $this->requestJson('POST', $url, $input, requestKey: $exitKey);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($exit['movement']['id'], $replay['movement']['id']);
        self::assertSame(-2, $replay['stock']['quantite']);

        $input['quantityDelta'] = -6;
        $this->requestJson('POST', $url, $input, requestKey: $exitKey);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(2, $this->entityManager()->getRepository(StockMovement::class)->count([]));
        $stocks = $this->requestJson('GET', '/api/stocks', [], 'admin');
        $stock = array_column($stocks['data'], null, 'pieceId')[$pieceId];
        self::assertSame(15, $stock['quantiteStockGeneral']);
        self::assertSame(8, $stock['totalSitesClient']);
    }

    private function requestJson(string $method, string $url, array $input, string $token = 'tech', ?string $requestKey = null): array
    {
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        if ($requestKey !== null) {
            $headers['HTTP_IDEMPOTENCY_KEY'] = $requestKey;
        }
        $this->client->jsonRequest($method, $url, $input, $headers);

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<OperationNotification> */
    private function notifications(): array
    {
        return $this->entityManager()->getRepository(OperationNotification::class)->findBy([], ['id' => 'ASC']);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
