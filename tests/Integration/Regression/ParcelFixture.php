<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Its foreign key is readonly: a flush that writes it, even with the same value, fails. */
#[ORM\Entity(table: 'parcels')]
final class ParcelFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: DepotFixture::class, foreignKey: 'depot_id')]
    public ?DepotFixture $depot = null;

    public function __construct(
        #[ORM\Column(name: 'depot_id')]
        public readonly int $depotId,
        #[ORM\Column]
        public string $label,
    ) {}
}
