<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A composite key declared after a column. */
#[ORM\Entity(table: 'bin_stock')]
final class BinStockFixture implements Entity
{
    #[ORM\Column]
    public int $quantity = 0;

    public function __construct(
        #[ORM\CompositeId(name: 'warehouse_code')]
        public readonly string $warehouse,
        #[ORM\CompositeId(type: 'int', insertable: false)]
        public readonly int $binNumber,
    ) {}
}
