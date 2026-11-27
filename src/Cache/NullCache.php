<?php

declare(strict_types=1);

namespace KaririCode\ORM\Cache;

// ── NullCache ────────────────────────────────────────────────────────

/**
 * No-op implementation of EntityCache.
 *
 * The default cache strategy — caching is opt-in per entity via #[Cacheable].
 * Replace with SecondLevelCache during bootstrap to enable actual caching.
 *
 * Never silently caches anything.
 */
final class NullCache implements EntityCache
{
    public function get(string $class, mixed $id): ?object
    {
        return null;
    }

    public function set(string $class, mixed $id, object $entity, int $ttl = 0): void {}

    public function invalidate(string $class, mixed $id): void {}

    public function invalidateClass(string $class): void {}

    public function invalidateRegion(string $region): void {}
}
