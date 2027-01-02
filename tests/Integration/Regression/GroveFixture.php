<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A node from the other side: persisting it carries over to the nodes that refer to it. */
#[ORM\Entity(table: 'nodes')]
final class GroveFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    /** @var iterable<NodeFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: NodeFixture::class, foreignKey: 'parent_id', cascade: ['persist'])]
    public iterable $nodes = [];

    public function __construct(
        #[ORM\Column]
        public string $name,
    ) {}
}
