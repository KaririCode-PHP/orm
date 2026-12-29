<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── QueryCache ───────────────────────────────────────────────────────

/**
 * Port for the read-model result cache: raw rows by key, never entities.
 *
 * ReadModelQuery::withCache() keys an entry by its tag and the SHA-256 of the
 * SQL and serialized bindings, stores the fetched rows and hydrates them
 * again on every hit, so results carry no object identity and stay outside
 * the unit of work. The key holds no tenant, so inside a transaction the query
 * leaves the cache alone (ADR-012). ArrayQueryCache, SharedQueryCache and
 * NullQueryCache ship with the ORM.
 *
 * Preconditions: rows hold only scalars and null (what PDO returns); a
 * shared backend (APCu, Redis) must keep them as given.
 *
 * Thread-safety: implementation-defined.
 *
 * Side effects: implementation-defined.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Cache\QueryCache\ArrayQueryCache;
 *
 * $cache = new ArrayQueryCache();
 * $rows = [['id' => 7, 'title' => 'Release notes']];
 * $cache->set(key: 'articles:latest', rows: $rows, ttlSeconds: 30);
 *
 * assert($cache->get('articles:latest')[0]['title'] === 'Release notes');
 * assert($cache->get('articles:drafts') === null);
 * ```
 *
 * References: ADR-012; SPEC-001 §11.2.
 *
 * @api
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
