<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Cacheable ────────────────────────────────────────────────────────

/**
 * Opts an entity into second-level caching via KaririCode\Cache.
 *
 * Cache is opt-in per entity class — never silently enabled.
 * Cached entries are invalidated automatically on UoW flush for that entity.
 *
 * @see KaririCode\ORM\Cache\SecondLevelCache
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Cacheable
{
    public function __construct(
        /** Cache TTL in seconds. 0 = no TTL (cache forever until invalidated). */
        public readonly int    $ttl    = 300,
        /**
         * Cache region name — allows different entities to share a region
         * (e.g. all catalog entities share 'product_catalog').
         */
        public readonly string $region = 'default',
    ) {}
}
