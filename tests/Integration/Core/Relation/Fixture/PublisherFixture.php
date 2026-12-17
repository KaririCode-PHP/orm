<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Relation\RelationLoadMode;

/** Its magazines load with it (fetch: eager). */
#[ORM\Entity(table: 'publishers')]
final class PublisherFixture implements Entity
{
    /** @var list<MagazineFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: MagazineFixture::class, foreignKey: 'publisher_id', fetch: RelationLoadMode::EAGER)]
    public array $magazines = [];

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $name,
    ) {}
}
