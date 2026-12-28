<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Cache\QueryCache;

use Psr\Clock\ClockInterface;
use KaririCode\ORM\Core\Clock\UtcClock;
use KaririCode\ORM\Contract\QueryCache;

// ── ArrayQueryCache ──────────────────────────────────────────────────

/**
 * QueryCache in a PHP array, for read-model results repeated within one
 * request or worker.
 *
 * Entries expire by the clock at the next get() of their key; there is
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
 * ```php
 * use KaririCode\ORM\Core\Cache\QueryCache\ArrayQueryCache;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\ReadModel\ReadModel;
 * use KaririCode\ORM\Core\ReadModel\ReadModelHydrator;
 * use KaririCode\ORM\Core\ReadModel\ReadModelQuery;
 *
 * final readonly class ArticleView implements ReadModel
 * {
 *     public function __construct(public int $id, public string $title) {}
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE articles (id INTEGER, title TEXT)');
 * $db->execute("INSERT INTO articles VALUES (1, 'Release notes')");
 * $cache = new ArrayQueryCache();
 * $query = (new ReadModelQuery(ArticleView::class, $db, new ReadModelHydrator(), $cache))
 *     ->from('articles')
 *     ->withCache(ttlSeconds: 30);
 *
 * $query->get();
 * $db->execute('DELETE FROM articles');
 *
 * assert($query->get()[0]->title === 'Release notes' && $cache->size() === 1);
 * ```
 *
 * References: SPEC-001 §11.2; ADR-012.
 *
 * @api
 */
final class ArrayQueryCache implements QueryCache
{
    /**
     * Structure: [ key => ['rows' => list<array>, 'expires' => float|null] ]
     *
     * @var array<string, array{rows: list<array<string, mixed>>, expires: float|null}>
     */
    private array $store = [];

    /** @param ClockInterface $clock the time TTLs count from; UTC system time by default */
    public function __construct(
        private readonly ClockInterface $clock = new UtcClock(),
    ) {}

    #[\Override]
    public function get(string $key): ?array
    {
        if (!isset($this->store[$key])) {
            return null;
        }

        $entry = $this->store[$key];

        if ($entry['expires'] !== null && $this->seconds() > $entry['expires']) {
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
            'expires' => $ttlSeconds > 0 ? $this->seconds() + (float) $ttlSeconds : null,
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

    /** The clock's instant as seconds since the epoch, with microseconds. */
    private function seconds(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
