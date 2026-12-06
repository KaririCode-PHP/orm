<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Cacheable ────────────────────────────────────────────────────────

/**
 * Second-level cache opt-in: names the region SecondLevelCache keeps this
 * entity's instances under.
 *
 * Nothing in the flush or repository path reads or invalidates the cache:
 * the application calls get(), set() and invalidate() on an EntityCache.
 * The TTL that applies is the one of the CacheRegion configured in
 * SecondLevelCache (300 s for a region it was not given), not the ttl
 * argument here, which ClassMetadata carries but nothing reads.
 *
 * Preconditions: entities sharing a region share invalidateRegion().
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `#[Entity(table: 'products'), Cacheable(region: 'catalog')]`
 *
 * References: SPEC-001 §11.1; QD-V433-COMPLIANCE (findings).
 *
 * @see \KaririCode\ORM\Cache\SecondLevelCache
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Cacheable
{
    public function __construct(
        /** Carried as ClassMetadata::$cacheTtl; SecondLevelCache takes the TTL of its CacheRegion instead. */
        public readonly int    $ttl    = 300,
        /**
         * Cache region name — allows different entities to share a region
         * (e.g. all catalog entities share 'product_catalog').
         */
        public readonly string $region = 'default',
    ) {}
}
