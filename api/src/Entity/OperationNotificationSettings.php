<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'operation_notification_settings')]
class OperationNotificationSettings
{
    #[ORM\Id]
    #[ORM\Column]
    private int $id = 1;

    #[ORM\Column(length: 254)]
    private string $recipient = '';

    #[ORM\Column]
    private array $cc = [];
}
