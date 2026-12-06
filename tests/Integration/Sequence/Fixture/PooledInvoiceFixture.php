<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Sequence\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Ids three at a time from pooled_invoices_seq, created with INCREMENT BY 3. */
#[ORM\Entity(table: 'pooled_invoices')]
final class PooledInvoiceFixture implements Entity
{
    #[ORM\Id(strategy: 'sequence', sequenceName: 'pooled_invoices_seq', allocationSize: 3)]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column]
        public string $number,
    ) {}
}
