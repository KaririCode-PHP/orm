<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute\Cacheable;
use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Contract\Entity as EntityContract;

/** Tenant-scoped and cacheable: rows the cache would share across tenants. */
#[Entity(table: 'tenant_settings', rlsEnabled: true)]
#[Cacheable(region: 'settings')]
final class CacheableTenantFixture implements EntityContract
{
    #[Id]
    public readonly int $id;
}
