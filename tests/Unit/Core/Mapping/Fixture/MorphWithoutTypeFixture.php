<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A polymorphic relation that does not say which column holds the type. */
#[ORM\Entity(table: 'morphs')]
final class MorphWithoutTypeFixture implements Entity
{
    #[ORM\Id]
    public int $id = 1;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: Entity::class, foreignKey: 'target_id', polymorphic: true)]
    public ?Entity $target = null;
}
