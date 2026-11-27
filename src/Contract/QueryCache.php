<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── QueryCache ───────────────────────────────────────────────────────

/**
 * Second-level read-model result cache.
 *
 * Implementations: ArrayQueryCache (in-process, per-request),
 * NullQueryCache (no-op, default). Wire a shared cache (APCu, Redis)
 * by implementing this interface in application code.
 *
 * Cache keys are derived from SQL + bindings; the ORM never stores entity
 * objects here — only serialized raw result arrays, keeping the cache
 * portable and PHP-version-agnostic.
 *
 * ADR-ORM-022: ReadModelQuery result cache lives outside UoW. Cached rows
 * are hydrated fresh on each hit — intentionally sacrificing object identity
 * for throughput on read-heavy projections.
 */
interface QueryCache
{
    /**
     * Returns cached rows for the given key, or null on a miss.
     *
     * @return list<array<string, mixed>>|null
     */
    public function get(string $key): ?array;

    /**
     * Stores rows under the key for $ttlSeconds.
     * A TTL of 0 means "cache indefinitely" (until eviction or reset()).
     *
     * @param list<array<string, mixed>> $rows
     */
    public function set(string $key, array $rows, int $ttlSeconds = 0): void;

    public function delete(string $key): void;

    public function clear(): void;
}
