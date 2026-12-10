<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'site_write_receipt')]
class SiteWriteReceipt
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public readonly Site $site,
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public readonly User $actor,
        #[ORM\Id]
        #[ORM\Column(length: 24)]
        public readonly string $operation,
        #[ORM\Id]
        #[ORM\Column(length: 36)]
        public readonly string $requestKey,
        #[ORM\Column(length: 64)]
        public readonly string $requestHash,
        #[ORM\Column]
        public readonly int $resourceId,
    ) {
    }
}
