<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Addresses refer to its code and not to its id. */
#[ORM\Entity(table: 'countries')]
final class CountryFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    public function __construct(
        #[ORM\Column]
        public int $code,
        #[ORM\Column]
        public string $name,
    ) {}
}
