<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Logging;

use KaririCode\ORM\Contract\QueryLogger;

// ── InMemoryQueryLogger ──────────────────────────────────────────────

/**
 * QueryLogger that keeps every statement in memory, for N+1 checks in
 * tests and middleware, slow-query reports and exact-SQL assertions.
 *
 * Each entry holds the SQL, the bindings as given and the duration in
 * milliseconds. slow() returns the entries at or above a threshold;
 * containing() matches a substring of the SQL, case-sensitively.
 *
 * Preconditions: bindings may hold personal data or secrets; keep the log
 * out of responses and persistent logs.
 *
 * Thread-safety: per-request state; call reset() at the start of each
 * request in a long-running worker, or memory grows.
 *
 * Side effects: memory only.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
 *
 * $logger = new InMemoryQueryLogger();
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''), queryLogger: $logger);
 * $db->execute('CREATE TABLE orders (id INTEGER)');
 * foreach ([1, 2] as $id) {
 *     $db->fetchOne('SELECT * FROM orders WHERE id = :id', ['id' => $id]);
 * }
 *
 * assert(count($logger->containing('FROM orders WHERE')) === 2);
 * ```
 *
 * References: SPEC-001 §6.1.
 *
 * @api
 */
final class InMemoryQueryLogger implements QueryLogger
{
    /** @var list<array{sql: string, bindings: array<int|string, mixed>, durationMs: float}> */
    private array $log = [];

    #[\Override]
    public function log(string $sql, array $bindings, float $durationMs): void
    {
        $this->log[] = ['sql' => $sql, 'bindings' => $bindings, 'durationMs' => $durationMs];
    }

    /** @return list<array{sql: string, bindings: array<int|string, mixed>, durationMs: float}> */
    public function all(): array
    {
        return $this->log;
    }

    public function count(): int
    {
        return count($this->log);
    }

    /**
     * Returns queries exceeding $thresholdMs.
     *
     * @return list<array{sql: string, bindings: array<int|string, mixed>, durationMs: float}>
     */
    public function slow(float $thresholdMs = 100.0): array
    {
        return array_values(
            array_filter($this->log, static fn(array $q) => $q['durationMs'] >= $thresholdMs),
        );
    }

    /**
     * Returns queries whose SQL contains $fragment.
     *
     * @return list<array{sql: string, bindings: array<int|string, mixed>, durationMs: float}>
     */
    public function containing(string $fragment): array
    {
        return array_values(
            array_filter($this->log, static fn(array $q) => str_contains($q['sql'], $fragment)),
        );
    }

    /** Clears collected log. Call at request cycle start. */
    public function reset(): void
    {
        $this->log = [];
    }
}
