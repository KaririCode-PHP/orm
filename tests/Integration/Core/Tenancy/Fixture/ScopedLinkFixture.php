<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'wt_links', rlsEnabled: true)]
final class ScopedLinkFixture implements Entity
{
    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: self::class, foreignKey: 'parent_id')]
    public ?self $parent = null;

    public function __construct(
        #[ORM\Id]
        public readonly string $id,
        #[ORM\Column]
        public readonly string $tenantId,
        #[ORM\Column(nullable: true)]
        public ?string $parentId = null,
    ) {}
}
