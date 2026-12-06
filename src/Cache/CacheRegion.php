<?php

declare(strict_types=1);

namespace KaririCode\ORM\Cache;

// ── CacheRegion ──────────────────────────────────────────────────────

/**
 * Immutable configuration for a named cache region.
 *
 * Multiple entity classes can share a region — invalidating the region
 * clears all entries regardless of class. Useful for catalog data where
 * all types expire together (e.g. 'product_catalog' covering Product,
 * Category, Tag).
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
     * Returns the cache key for an entity instance.
     *
     * Format: "{region}:{ClassSlug}::{id}"
     * The double-colon before the id ensures no prefix collision between
     * class FQCNs that share a common prefix (e.g. Product vs ProductVariant).
     * Single-colon class/region separators are sufficient; the double-colon
     * is placed only between the class slug and the id.
     */
    public function cacheKey(string $class, mixed $id): string
    {
        $classSlug = str_replace('\\', '_', $class);
        // Composite identities are arrays: serialized, so two ids never share a key.
        $idKey = is_scalar($id) ? (string) $id : serialize($id);
        return "{$this->name}:{$classSlug}::{$idKey}";
    }
}
