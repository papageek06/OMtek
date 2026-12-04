<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Enum\CategoriePiece;
use App\Entity\Imprimante;
use App\Entity\Modele;
use App\Entity\OperationNotification;
use App\Entity\Piece;
use App\Entity\RapportImprimante;
use App\Entity\Site;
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

    private function requestJson(string $method, string $url, array $input, string $token = 'tech'): array
    {
        $this->client->jsonRequest($method, $url, $input, ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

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
