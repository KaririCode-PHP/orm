<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Read-only: reference data the application loads but never writes. */
#[ORM\Entity(table: 'countries', readOnly: true)]
final class CountryViewFixture implements Entity
{
    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $name,
    ) {}
}
