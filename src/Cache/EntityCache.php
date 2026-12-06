<?php

declare(strict_types=1);

namespace KaririCode\ORM\Cache;

// ── EntityCache ──────────────────────────────────────────────────────

/**
 * Port for a second-level entity cache keyed by class and identity, with
 * eviction by entity, class or region.
 *
 * The ORM ships SecondLevelCache (in-process) and NullCache. Nothing in the
 * unit of work, the session or the repositories calls this port: the
 * application reads, fills and evicts it, typically around find() and after
 * flush().
 *
 * Preconditions: the class's metadata defines the region (#[Cacheable]);
 * an id is the identity ClassMetadata gives (an array when composite).
 *
 * Thread-safety: implementation-defined; the in-process one is per worker.
 *
 * Side effects: implementation-defined.
 *
 * Example:
 *
 *     $user = $cache->get(User::class, 7) ?? $users->find(7);
 *     $cache->invalidate(User::class, 7);   // after a flush that changed it
 *
 * References: SPEC-001 §11.1; QD-V433-COMPLIANCE (findings).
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
