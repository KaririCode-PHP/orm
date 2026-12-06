<?php

declare(strict_types=1);

namespace KaririCode\ORM\Cache\QueryCache;

use KaririCode\ORM\Contract\QueryCache;

// ── NullQueryCache ───────────────────────────────────────────────────

/**
 * No-op cache — always misses, never stores.
 *
 * Default implementation. Zero overhead for applications that do not
 * need query result caching.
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
