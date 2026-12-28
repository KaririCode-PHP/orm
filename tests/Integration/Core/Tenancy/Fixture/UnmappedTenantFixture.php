<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Declared tenant-scoped, with no property for the tenant_id column. */
#[ORM\Entity(table: 'wt_notes', rlsEnabled: true)]
final class UnmappedTenantFixture implements Entity
{
    public function __construct(
        #[ORM\Id]
        public readonly string $id,
        #[ORM\Column]
        public string $body,
    ) {}
}
