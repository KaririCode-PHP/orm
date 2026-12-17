<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A version that may still be null, or come back from a driver as a numeric string. */
#[ORM\Entity(table: 'loose_versions')]
final class LooseVersionFixture implements Entity
{
    #[ORM\Version]
    public int|string|null $version = null;

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $name,
    ) {}
}
