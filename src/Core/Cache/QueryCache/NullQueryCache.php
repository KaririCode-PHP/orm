<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Cache\QueryCache;

use KaririCode\ORM\Contract\QueryCache;

// ── NullQueryCache ───────────────────────────────────────────────────

/**
 * QueryCache that never stores: every get() misses, so read-model queries
 * always reach the database. The default.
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
 * use KaririCode\ORM\Core\Cache\QueryCache\NullQueryCache;
 *
 * $cache = new NullQueryCache();
 * $cache->set('articles:latest', [['id' => 7]], ttlSeconds: 30);
 *
 * assert($cache->get('articles:latest') === null);   // read models always query the database
 * ```
 *
 * References: SPEC-001 §11.2; ADR-012.
 *
 * @api
 */
final class NullQueryCache implements QueryCache
{
    #[\Override]
    public function get(string $key): ?array
    {
        return null;
    }

    #[\Override]
    public function set(string $key, array $rows, int $ttlSeconds = 0): void {}

    #[\Override]
    public function delete(string $key): void {}

    #[\Override]
    public function clear(): void {}
}
