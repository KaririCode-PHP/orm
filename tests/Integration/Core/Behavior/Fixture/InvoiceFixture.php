<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Behavior\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Behavior\Blameable;

/** Its author is under a name of its own, its last editor under the default one. */
#[ORM\Entity(table: 'bl_invoices')]
#[Blameable(createdByProperty: 'author')]
final class InvoiceFixture implements Entity
{
    #[ORM\Column(nullable: true)]
    public ?string $author = null;

    #[ORM\Column(name: 'updated_by', nullable: true)]
    public ?string $updatedBy = null;

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $total,
    ) {}
}
