<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Cache;

// ── NullCache ────────────────────────────────────────────────────────

/**
 * EntityCache that stores nothing: every get() misses and every write is
 * dropped, the default where no second-level cache is configured.
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Cache\NullCache;
 *
 * $cache = new NullCache();
 * $cache->set('App\\Product', 7, ['id' => 7]);
 *
 * assert($cache->get('App\\Product', 7) === null);   // every read goes to the database
 * ```
 *
 * References: SPEC-001 §11.1.
 *
 * @api
 */
final class NullCache implements EntityCache
{
    #[\Override]
    public function get(string $class, mixed $id): ?array
    {
        return null;
    }

    #[\Override]
    public function set(string $class, mixed $id, array $row, ?int $ttl = null): void {}

    #[\Override]
    public function invalidate(string $class, mixed $id): void {}

    #[\Override]
    public function invalidateClass(string $class): void {}

    #[\Override]
    public function invalidateRegion(string $region): void {}
}
