<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Embeds DimensionsFixture: only its width and height are columns. */
#[ORM\Entity(table: 'crates')]
final class CrateFixture implements Entity
{
    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Embedded(class: DimensionsFixture::class, prefix: 'dim_')]
        public DimensionsFixture $size,
    ) {}
}
