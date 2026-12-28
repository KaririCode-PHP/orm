<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Behavior\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** The properties of a blameable entity without its attribute. */
#[ORM\Entity(table: 'bl_invoices')]
final class PlainInvoiceFixture implements Entity
{
    #[ORM\Column(name: 'updated_by', nullable: true)]
    public ?string $updatedBy = null;

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $total,
    ) {}
}
