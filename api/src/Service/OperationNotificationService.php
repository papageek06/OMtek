<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Intervention;
use App\Entity\OperationNotification;
use App\Entity\Site;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class OperationNotificationService
{
    private const TITLES = [
        'intervention' => 'Compte rendu d’intervention',
        'stock' => 'Mise à jour du stock',
        'delivery' => 'Bon de livraison',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OperationNotificationPdf $pdf,
        #[AutowireServiceClosure(MailerInterface::class)]
        private readonly \Closure $mailer,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(default:default_mailer_from:MAILER_FROM)%')]
        private readonly string $from,
        #[Autowire('%env(default:default_mailer_from_name:MAILER_FROM_NAME)%')]
        private readonly string $fromName,
    ) {
    }

    /** @return array{recipient: string, cc: list<string>} */
    public function settings(): array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT recipient, cc FROM operation_notification_settings WHERE id = 1',
        );

        return $row === false
            ? ['recipient' => '', 'cc' => []]
            : ['recipient' => $row['recipient'], 'cc' => json_decode($row['cc'], true, flags: JSON_THROW_ON_ERROR)];
    }

    /** @param list<string> $cc */
    public function saveSettings(string $recipient, array $cc): void
    {
        $db = $this->em->getConnection();
        $fields = ['recipient' => $recipient, 'cc' => json_encode($cc, JSON_THROW_ON_ERROR)];
        try {
            $db->insert('operation_notification_settings', ['id' => 1] + $fields);
        } catch (UniqueConstraintViolationException) {
            $db->update('operation_notification_settings', $fields, ['id' => 1]);
        }
    }

    /** @param list<string> $lines */
    public function record(string $type, Site $site, string $operationKey, array $lines, ?Intervention $intervention = null): ?int
    {
        $db = $this->em->getConnection();
        if ($db->fetchOne('SELECT id FROM operation_notification WHERE operation_key = ?', [$operationKey]) !== false) {
            return null;
        }

        $title = self::TITLES[$type];
        $siteName = trim(preg_replace('/\s+/u', ' ', $site->getNom()) ?? '');
        $subject = mb_substr($title . ' - ' . $siteName, 0, 255);
        $lines = ['Site : ' . $siteName, ...$lines];
        try {
            $db->insert('operation_notification', [
                'type' => $type,
                'operation_key' => $operationKey,
                'site_id' => $site->getId(),
                'intervention_id' => $intervention?->getId(),
                'subject' => $subject,
                'body' => implode("\n", $lines),
                'pdf' => $this->pdf->render($title, $lines),
                'status' => 'pending',
                'attempts' => 0,
                'created_at' => new \DateTimeImmutable(),
            ], ['pdf' => Types::BLOB, 'created_at' => Types::DATETIME_IMMUTABLE]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return (int) $db->lastInsertId();
    }

    public function deliver(?int $id): void
    {
        if ($id === null) {
            return;
        }

        try {
            $this->send($id);
        } catch (\Throwable $error) {
            $this->logger->error('Impossible de traiter la notification de l’opération.', [
                'id' => $id, 'exception' => $error,
            ]);
        }
    }

    public function send(int $id): void
    {
        $db = $this->em->getConnection();
        $settings = $this->settings();
        if ($settings['recipient'] === '') {
            $db->executeStatement(
                "UPDATE operation_notification SET status = 'unconfigured' WHERE id = ? AND status IN ('pending', 'unconfigured')",
                [$id],
            );
            return;
        }

        $claimed = $db->executeStatement(
            "UPDATE operation_notification SET status = 'sending', attempts = attempts + 1, last_attempt_at = ?
             WHERE id = ? AND status IN ('pending', 'failed', 'unconfigured')",
            [new \DateTimeImmutable(), $id],
            [Types::DATETIME_IMMUTABLE, Types::INTEGER],
        );
        if ($claimed !== 1) {
            return;
        }

        $notice = $this->em->find(OperationNotification::class, $id);
        if (!$notice instanceof OperationNotification) {
            return;
        }

        try {
            ($this->mailer)()->send((new Email())
                ->from(new Address($this->from, $this->fromName))
                ->to($settings['recipient'])
                ->cc(...$settings['cc'])
                ->subject($notice->subject)
                ->text($notice->body)
                ->attach($this->pdfContents($notice), $this->filename($notice), 'application/pdf'));
        } catch (\Throwable $error) {
            $db->update('operation_notification', ['status' => 'failed'], ['id' => $id]);
            $this->logger->warning('Échec d’envoi de la notification de l’opération.', ['id' => $id, 'exception' => $error]);
            return;
        }

        $db->update('operation_notification', ['status' => 'sent'], ['id' => $id]);
        $this->logger->info('Notification de l’opération envoyée.', ['id' => $id]);
    }

    public function filename(OperationNotification $notice): string
    {
        return sprintf('omtek-%s-%d.pdf', $notice->type, $notice->id);
    }

    public function pdfContents(OperationNotification $notice): string
    {
        if (is_resource($notice->pdf)) {
            rewind($notice->pdf);

            return stream_get_contents($notice->pdf);
        }

        return $notice->pdf;
    }
}
