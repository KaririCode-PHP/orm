<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Belongs to a photo or a video, as remarkable_type names it. */
#[ORM\Entity(table: 'remarks')]
final class RemarkFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: Entity::class, foreignKey: 'remarkable_id', polymorphic: true, morphType: 'remarkable_type')]
    public ?Entity $remarkable = null;

    #[ORM\Column(name: 'remarkable_type')]
    public ?string $remarkableType = null;

    #[ORM\Column(name: 'remarkable_id')]
    public ?int $remarkableId = null;

    public function __construct(
        #[ORM\Column]
        public string $body,
    ) {}
}
