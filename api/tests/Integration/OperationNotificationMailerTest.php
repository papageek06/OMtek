<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\OperationNotification;
use App\Entity\Site;
use App\Service\OperationNotificationPdf;
use App\Service\OperationNotificationService;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class OperationNotificationMailerTest extends TestCase
{
    public function testTransportFailureKeepsPdfAndRetryReusesItsContents(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        $site = (new Site())->setNom('Site de recette');
        $em->persist($site);
        $em->flush();

        $messages = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (Email $email) use (&$messages): void {
                $messages[] = $email;
                if (count($messages) === 1) {
                    throw new TransportException('Échec SMTP simulé');
                }
            },
        );
        $service = new OperationNotificationService(
            $em, new OperationNotificationPdf(), static fn () => $mailer, new NullLogger(), 'omtek@example.test', 'OMtek',
        );
        $id = $service->record('stock', $site, 'stock-movement-1', ['Toner cyan : 4 à 3']);
        self::assertNotNull($id);
        $service->deliver($id);
        $db = $em->getConnection();
        self::assertSame('unconfigured', $db->fetchOne('SELECT status FROM operation_notification WHERE id = ?', [$id]));

        $service->saveSettings('contact@example.test', ['cc1@example.test', 'cc2@example.test']);
        $service->deliver($id);
        self::assertSame('failed', $db->fetchOne('SELECT status FROM operation_notification WHERE id = ?', [$id]));

        $notice = $em->find(OperationNotification::class, $id);
        self::assertInstanceOf(OperationNotification::class, $notice);
        $pdf = $service->pdfContents($notice);
        self::assertStringStartsWith('%PDF-', $pdf);

        $service->deliver($id);
        $service->deliver($id);
        self::assertNull($service->record('stock', $site, 'stock-movement-1', ['Autres données']));
        self::assertSame('sent', $db->fetchOne('SELECT status FROM operation_notification WHERE id = ?', [$id]));
        self::assertSame(2, (int) $db->fetchOne('SELECT attempts FROM operation_notification WHERE id = ?', [$id]));

        foreach ($messages as $message) {
            self::assertSame('contact@example.test', $message->getTo()[0]->getAddress());
            self::assertSame(['cc1@example.test', 'cc2@example.test'], array_map(
                static fn (Address $address): string => $address->getAddress(),
                $message->getCc(),
            ));
            self::assertStringContainsString('Toner cyan : 4 à 3', $message->getTextBody());
            self::assertCount(1, $message->getAttachments());
            self::assertSame($pdf, $message->getAttachments()[0]->getBody());
        }
    }
}
