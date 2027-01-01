<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Takes its id in a callback of its insert, later than one that the constructor gives. */
#[ORM\Entity(table: 'sponsors')]
final class SponsorFixture implements Entity
{
    #[ORM\Id]
    public ?string $id = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
    ) {}

    #[ORM\PrePersist]
    public function identify(): void
    {
        $this->id ??= 'sponsor-' . $this->name;
    }
}
