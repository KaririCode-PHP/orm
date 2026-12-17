<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Bulk\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'items')]
final class ItemFixture implements Entity
{
    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $name,
        #[ORM\Column]
        public int $stock = 0,
    ) {}
}
