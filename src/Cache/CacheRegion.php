<?php

declare(strict_types=1);

namespace KaririCode\ORM\Cache;

// ── CacheRegion ──────────────────────────────────────────────────────

/**
 * Settings of one named cache region in SecondLevelCache: its TTL and the
 * key format of its entries.
 *
 * Keys are "{region}:{class with _ for \}::{id}", a composite id
 * serialized, so ids of classes that share a prefix never collide. Entities
 * of several classes may share a region and are evicted together by
 * invalidateRegion().
 *
 * Preconditions: ttl in seconds, 0 for no expiry. maxItems is carried but
 * SecondLevelCache does not enforce it.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `new SecondLevelCache($metadata, ['catalog' => new CacheRegion('catalog', ttl: 600)])`
 *
 * References: SPEC-001 §11.1.
 */
final readonly class CacheRegion
{
    public function __construct(
        public string $name,
        /** Cache TTL in seconds. 0 = no expiry until explicit invalidation. */
        public int    $ttl      = 300,
        /** Maximum number of entries stored in this region (0 = unlimited). */
        public int    $maxItems = 0,
    ) {}

    /**
     * The key of one entity's entry in this region.
     *
     * Format: "{region}:{ClassSlug}::{id}"
     * The double-colon before the id ensures no prefix collision between
     * class FQCNs that share a common prefix (e.g. Product vs ProductVariant).
     * Single-colon class/region separators are sufficient; the double-colon
     * is placed only between the class slug and the id.
     */
    public function cacheKey(string $class, mixed $id): string
    {
        $classSlug = str_replace(search: '\\', replace: '_', subject: $class);
        // Composite identities are arrays: serialized, so two ids never share a key.
        $idKey = is_scalar($id) ? (string) $id : serialize($id);
        return "{$this->name}:{$classSlug}::{$idKey}";
    }
}
