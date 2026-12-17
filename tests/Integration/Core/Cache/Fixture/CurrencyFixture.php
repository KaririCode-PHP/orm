<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Cache\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A cacheable, soft-deletable reference entity that counts its postLoads. */
#[ORM\Entity(table: 'currencies')]
#[ORM\Cacheable(region: 'reference', ttl: 60)]
#[ORM\SoftDeletable(column: 'deleted_at')]
final class CurrencyFixture implements Entity
{
    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    /** Not mapped: incremented by countLoad() */
    public int $loads = 0;

    public function __construct(
        #[ORM\Id]
        public readonly string $code,
        #[ORM\Column]
        public string $name,
    ) {}

    #[ORM\PostLoad]
    public function countLoad(): void
    {
        ++$this->loads;
    }
}
