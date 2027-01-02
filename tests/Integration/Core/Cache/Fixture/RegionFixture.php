<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Cache\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Not cacheable itself; its soft delete carries over to its currencies, which are. */
#[ORM\Entity(table: 'regions')]
#[ORM\SoftDeletable(column: 'deleted_at', cascade: ['currencies'])]
final class RegionFixture implements Entity
{
    /** @var iterable<CurrencyFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: CurrencyFixture::class, foreignKey: 'region_code')]
    public iterable $currencies = [];

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\Id]
        public readonly string $code,
    ) {}
}
