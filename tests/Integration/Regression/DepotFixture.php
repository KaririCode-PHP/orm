<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Persisting a depot carries over to its parcels. */
#[ORM\Entity(table: 'depots')]
final class DepotFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    /** @var iterable<ParcelFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: ParcelFixture::class, foreignKey: 'depot_id', cascade: ['persist'])]
    public iterable $parcels = [];

    public function __construct(
        #[ORM\Column]
        public string $city,
    ) {}
}
