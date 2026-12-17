<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A database-generated key typed loosely, so the value read back keeps its PHP type. */
#[ORM\Entity(table: 'generated_keys')]
final class GeneratedKeyFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int|string $id;

    public function __construct(#[ORM\Column] public string $name) {}
}
