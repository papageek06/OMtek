<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'general_stock_write_receipt')]
class GeneralStockWriteReceipt
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public readonly User $actor,
        #[ORM\Id]
        #[ORM\Column(length: 36)]
        public readonly string $requestKey,
        #[ORM\Column]
        public readonly int $pieceId,
        #[ORM\Column]
        public readonly int $quantityDelta,
        #[ORM\Column]
        public readonly int $movementId,
    ) {
    }
}
