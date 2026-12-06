<?php

declare(strict_types=1);

namespace KaririCode\ORM\Cache\QueryCache;

use KaririCode\ORM\Contract\QueryCache;

// ── ArrayQueryCache ──────────────────────────────────────────────────

/**
 * QueryCache in a PHP array, for read-model results repeated within one
 * request or worker.
 *
 * Entries expire by microtime(true) at the next get() of their key; there is
 * no eviction by size, so size() grows with the distinct keys stored until
 * clear() or delete().
 *
 * Preconditions: ttlSeconds 0 keeps an entry until it is deleted. Cross-
 * process sharing needs another implementation (APCu, Redis).
 *
 * Thread-safety: per-process state; clear() it between requests when the
 * results depend on the tenant or the user.
 *
 * Side effects: memory only.
 *
 * Example:
 *
 *     $query = new ReadModelQuery(
 *         readModelClass: ArticleView::class, connection: $connection,
 *         hydrator: $hydrator, queryCache: new ArrayQueryCache(),
 *     );
 *     $rows = $query->from('articles')->withCache(ttlSeconds: 30)->get();
 *
 * References: SPEC-001 §11.2; ADR-012.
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
