<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Cache;

// ── CacheRegion ──────────────────────────────────────────────────────

/**
 * Settings of one named cache region in SecondLevelCache: its TTL, its
 * size bound and the key format of its entries.
 *
 * Keys are "{region}:{class with _ for \}::{id}", so ids of classes that
 * share a prefix never collide. A composite id is keyed by column name in
 * sorted order with its values as strings, so find(['b' => 2, 'a' => '1'])
 * and the identity a flush evicts, ['a' => 1, 'b' => 2], share a key. Entities
 * of several classes may share a region and are evicted together by
 * invalidateRegion().
 *
 * Preconditions: ttl in seconds, 0 for no expiry, used for an entity whose
 * #[Cacheable] sets none; maxItems 0 for no bound, otherwise the least
 * recently used row goes first.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Cache\CacheRegion;
 *
 * $region = new CacheRegion('catalog', ttl: 600, maxItems: 10_000);
 *
 * assert($region->cacheKey('App\\Product', 7) === 'catalog:App_Product::7');
 * ```
 *
 * References: SPEC-001 §11.1.
 *
 * @api
 */
final readonly class CacheRegion
{
    public function __construct(
        public string $name,
        /** Cache TTL in seconds. 0 = no expiry until explicit invalidation. */
        public int    $ttl      = 300,
        /** Maximum number of rows kept in this region (0 = unlimited); the least recently used is evicted. */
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

        return "{$this->name}:{$classSlug}::" . self::idKey($id);
    }

    /** A scalar as a string; a composite id as JSON of its columns in sorted order, values as strings. */
    private static function idKey(mixed $id): string
    {
        if (!is_array($id)) {
            return is_scalar($id) ? (string) $id : serialize($id);
        }

        ksort($id);

        return json_encode(array_map(static fn(mixed $value): mixed => is_scalar($value) ? (string) $value : $value, $id), JSON_THROW_ON_ERROR);
    }
}
