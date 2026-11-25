<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'operation_notification')]
#[ORM\UniqueConstraint(name: 'uniq_operation_notification_key', columns: ['operation_key'])]
#[ORM\Index(name: 'idx_operation_notification_site', columns: ['site_id', 'id'])]
#[ORM\Index(name: 'idx_operation_notification_intervention', columns: ['intervention_id', 'id'])]
class OperationNotification
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Site $site;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    public ?Intervention $intervention = null;

    #[ORM\Column(length: 20)]
    public string $type;

    #[ORM\Column(length: 96)]
    public string $operationKey;

    #[ORM\Column(length: 255)]
    public string $subject;

    #[ORM\Column(type: Types::TEXT)]
    public string $body;

    #[ORM\Column(type: Types::BLOB)]
    public mixed $pdf;

    #[ORM\Column(length: 24)]
    public string $status;

    #[ORM\Column]
    public int $attempts = 0;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastAttemptAt = null;
}
