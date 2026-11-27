<?php

declare(strict_types=1);

namespace KaririCode\ORM\Cache;

// ── EntityCache ──────────────────────────────────────────────────────

/**
 * Second-level entity cache abstraction.
 *
 * Implementations wrap any PSR-6 / PSR-16 cache backend.
 * The default is NullCache (opt-in, never silently cached).
 *
 * Cache keys are namespaced by region: "{region}:{class}:{id}".
 * Invalidation on flush is automatic — UoW calls invalidate() after commit.
 *
 * @see NullCache
 * @see SecondLevelCache
 */
interface EntityCache
{
    /**
     * Returns a cached entity or null if not found / expired.
     *
     * @param class-string $class
     */
    public function get(string $class, mixed $id): ?object;

    /**
     * Stores an entity in the cache.
     *
     * @param class-string $class
     * @param int          $ttl   seconds; 0 = no expiry
     */
    public function set(string $class, mixed $id, object $entity, int $ttl = 0): void;

    /**
     * Removes a single entity from the cache.
     *
     * @param class-string $class
     */
    public function invalidate(string $class, mixed $id): void;

    /**
     * Removes all entries for the given entity class.
     *
     * @param class-string $class
     */
    public function invalidateClass(string $class): void;

    /**
     * Removes all entries in the given cache region.
     */
    public function invalidateRegion(string $region): void;
}
