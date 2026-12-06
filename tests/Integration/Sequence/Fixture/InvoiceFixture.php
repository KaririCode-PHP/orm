<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Sequence\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** An id from the default sequence, invoices_id_seq. */
#[ORM\Entity(table: 'invoices')]
final class InvoiceFixture implements Entity
{
    #[ORM\Id(strategy: 'sequence')]
    public readonly int $id;

    public function __construct(
        #[ORM\Column]
        public string $number,
    ) {}
}
