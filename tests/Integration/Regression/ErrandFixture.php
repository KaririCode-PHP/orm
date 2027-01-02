<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Two relations give its readonly key. */
#[ORM\Entity(table: 'nodes')]
final class ErrandFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Column(name: 'parent_id')]
    public readonly ?int $parentId;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: NodeFixture::class, foreignKey: 'parent_id')]
    public ?NodeFixture $asked = null;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: NodeFixture::class, foreignKey: 'parent_id')]
    public ?NodeFixture $answered = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
    ) {}
}
