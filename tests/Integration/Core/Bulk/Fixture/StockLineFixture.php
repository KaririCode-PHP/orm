<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Bulk\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'stock_lines')]
final class StockLineFixture implements Entity
{
    public function __construct(
        #[ORM\CompositeId(name: 'warehouse', type: 'string')]
        public readonly string $warehouse,
        #[ORM\CompositeId(name: 'sku', type: 'string')]
        public readonly string $sku,
        #[ORM\Column]
        public int $quantity = 0,
    ) {}
}
