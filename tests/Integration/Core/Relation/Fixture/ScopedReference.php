<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'scoped_references', rlsEnabled: true)]
final class ScopedReference implements Entity
{
    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: Entity::class, foreignKey: 'target_id', polymorphic: true, morphType: 'target_type')]
    public ?Entity $target = null;

    public function __construct(
        #[ORM\Id]
        public int $id,
        #[ORM\Column]
        public ?string $targetType,
        #[ORM\Column]
        public int|string|null $targetId,
        #[ORM\Column]
        public string $tenantId = 'acme',
    ) {}
}
