<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

use KaririCode\ORM\Exception\CacheableTenantScopedException;

// ── Cacheable ────────────────────────────────────────────────────────

/**
 * Second-level cache opt-in: names the region the EntityCache keeps this
 * entity's rows under, and how long they live.
 *
 * AbstractRepository::find() reads through the cache and the unit of work
 * evicts the rows a flush changes or removes, after the outermost commit.
 * ttl, in seconds (0 for no expiry), overrides the region's; null leaves it
 * to the CacheRegion (300 s for a region the cache was not given).
 *
 * Preconditions: entities sharing a region share invalidateRegion(); a
 * tenant-scoped entity (#[Entity(rlsEnabled: true)]) cannot be cacheable
 * (CacheableTenantScopedException), since its rows depend on the tenant.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Cacheable;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'products'), Cacheable(ttl: 3600, region: 'catalog')]
 * final class Product implements EntityContract
 * {
 *     #[Id] public string $sku;
 * }
 *
 * $meta = (new AttributeReader())->read(Product::class);
 *
 * assert($meta->isCacheable() && $meta->cacheRegion === 'catalog' && $meta->cacheTtl === 3600);
 * ```
 *
 * References: ADR-018; SPEC-001 §11.1.
 *
 * @see \KaririCode\ORM\Core\Cache\SecondLevelCache
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Cacheable
{
    public function __construct(
        /** Seconds a row lives (0 = no expiry); null takes the CacheRegion's. */
        public readonly ?int   $ttl    = null,
        /**
         * Cache region name — allows different entities to share a region
         * (e.g. all catalog entities share 'product_catalog').
         */
        public readonly string $region = 'default',
    ) {}
}
