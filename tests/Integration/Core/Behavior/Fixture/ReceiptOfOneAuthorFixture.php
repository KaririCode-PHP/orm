<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Behavior\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Behavior\Blameable;

/** Keeps who wrote it and has no property for who changed it. */
#[ORM\Entity(table: 'bl_receipts')]
#[Blameable]
final class ReceiptOfOneAuthorFixture implements Entity
{
    #[ORM\Column(name: 'created_by', nullable: true)]
    public ?string $createdBy = null;

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $total,
    ) {}
}
