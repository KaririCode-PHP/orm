<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Its id is 0 until the database generates one. Persisting a shelf carries over to its volumes and slots; removing it does not. */
#[ORM\Entity(table: 'shelves')]
final class ShelfFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public int $id = 0;

    /** @var iterable<VolumeFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: VolumeFixture::class, foreignKey: 'shelf_id', cascade: ['persist'])]
    public iterable $volumes = [];

    /** @var iterable<SlotFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: SlotFixture::class, foreignKey: 'shelf_id', cascade: ['persist'])]
    public iterable $slots = [];

    public function __construct(
        #[ORM\Column]
        public string $room,
    ) {}
}
