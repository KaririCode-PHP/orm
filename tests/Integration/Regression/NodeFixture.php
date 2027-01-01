<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Refers to a row of its own table, which may be itself; persisting it carries over to the parent. */
#[ORM\Entity(table: 'nodes')]
final class NodeFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: NodeFixture::class, foreignKey: 'parent_id', cascade: ['persist'])]
    public ?NodeFixture $parent = null;

    #[ORM\Column(name: 'parent_id')]
    public ?int $parentId = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
    ) {}
}
