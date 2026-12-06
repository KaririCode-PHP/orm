<?php

declare(strict_types=1);

namespace KaririCode\ORM\Cache;

// ── NullCache ────────────────────────────────────────────────────────

/**
 * EntityCache that stores nothing: every get() misses and every write is
 * dropped, for applications without a second-level cache.
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example: `$cache = $config->cacheEnabled ? new SecondLevelCache($metadata) : new NullCache();`
 *
 * References: SPEC-001 §11.1.
 */
final class NullCache implements EntityCache
{
    #[\Override]
    public function get(string $class, mixed $id): ?object
    {
        return null;
    }

    #[\Override]
    public function set(string $class, mixed $id, object $entity, int $ttl = 0): void {}

    #[\Override]
    public function invalidate(string $class, mixed $id): void {}

    #[\Override]
    public function invalidateClass(string $class): void {}

    #[\Override]
    public function invalidateRegion(string $region): void {}
}
