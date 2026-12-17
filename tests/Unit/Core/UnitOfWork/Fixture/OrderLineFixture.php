<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'order_lines')]
final class OrderLineFixture implements Entity
{
    public function __construct(
        #[ORM\CompositeId(name: 'order_id', type: 'int')]
        public readonly int $orderId,
        #[ORM\CompositeId(name: 'line_no', type: 'int')]
        public readonly int $lineNo,
        #[ORM\Column]
        public string $sku,
    ) {}
}
