<?php

declare(strict_types=1);

namespace KaririCode\ORM\Cache\QueryCache;

use KaririCode\ORM\Contract\QueryCache;

// ── ArrayQueryCache ──────────────────────────────────────────────────

/**
 * In-process read-model result cache backed by a PHP array.
 *
 * Appropriate for per-request caching in Swoole/RoadRunner workers where
 * the same projection is queried multiple times within one request cycle
 * (e.g. sidebar + main content both loading the same tenant config).
 *
 * For cross-request shared caching, implement QueryCache with APCu or Redis.
 *
 * TTL is enforced via microtime(true) — no external scheduler required.
 */
final class ArrayQueryCache implements QueryCache
{
    /**
     * Structure: [ key => ['rows' => list<array>, 'expires' => float|null] ]
     *
     * @var array<string, array{rows: list<array<string, mixed>>, expires: float|null}>
     */
    private array $store = [];

    #[\Override]
    public function get(string $key): ?array
    {
        if (!isset($this->store[$key])) {
            return null;
        }

        $entry = $this->store[$key];

        if ($entry['expires'] !== null && microtime(true) > $entry['expires']) {
            unset($this->store[$key]);
            return null;
        }

        return $entry['rows'];
    }

    #[\Override]
    public function set(string $key, array $rows, int $ttlSeconds = 0): void
    {
        $this->store[$key] = [
            'rows'    => $rows,
            'expires' => $ttlSeconds > 0 ? microtime(true) + (float) $ttlSeconds : null,
        ];
    }

    #[\Override]
    public function delete(string $key): void
    {
        unset($this->store[$key]);
    }

    #[\Override]
    public function clear(): void
    {
        $this->store = [];
    }

    public function size(): int
    {
        return count($this->store);
    }
}
