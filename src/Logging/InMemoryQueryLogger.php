<?php

declare(strict_types=1);

namespace KaririCode\ORM\Logging;

use KaririCode\ORM\Contract\QueryLogger;

// ── InMemoryQueryLogger ──────────────────────────────────────────────

/**
 * Collects all executed queries in memory for inspection.
 *
 * Primary use-cases:
 *   1. N+1 detection: assert $logger->count() <= $expected in test or middleware.
 *   2. Slow query warnings: $logger->slow(thresholdMs: 200).
 *   3. Integration test assertions: verify exact SQL emitted by a repository.
 *
 * Usage in bootstrap:
 *
 *   $logger     = new InMemoryQueryLogger();
 *   $connection = new Connection($config, queryLogger: $logger);
 *   // end of request:
 *   if ($logger->count() > 50) { ... }
 *   $logger->reset();
 *
 * ADR-ORM-019 §3.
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
