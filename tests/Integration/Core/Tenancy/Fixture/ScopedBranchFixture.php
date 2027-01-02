<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Tenant-scoped, with an id that the database generates; persisting it carries over to its parent. */
#[ORM\Entity(table: 'wt_branches', rlsEnabled: true)]
final class ScopedBranchFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public int $id = 0;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: self::class, foreignKey: 'parent_id', cascade: ['persist'])]
    public ?self $parent = null;

    #[ORM\Column(name: 'parent_id')]
    public ?int $parentId = null;

    public function __construct(
        #[ORM\Column(name: 'tenant_id')]
        public string $tenantId,
    ) {}
}
