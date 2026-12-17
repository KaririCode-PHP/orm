<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'assigned_keys')]
final class AssignedKeyFixture implements Entity
{
    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $name,
    ) {}
}
