<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── QueryLogger ──────────────────────────────────────────────────────

/**
 * Observes every SQL statement executed through Connection.
 *
 * Inject a QueryLogger into Connection at bootstrap to activate logging.
 * When null is injected, no overhead is incurred (zero-cost default).
 *
 * Implementations:
 *   - InMemoryQueryLogger  : collects all queries; used for N+1 detection and tests
 *   - NullQueryLogger      : explicit no-op (same as passing null, but type-safe)
 *
 * ADR-ORM-019 §2: Logging is a cross-cutting concern delegated to the connection layer.
 */
interface QueryLogger
{
    /**
     * Called after every successful statement execution.
     *
     * @param array<int|string, mixed> $bindings  bound parameter values, named or positional (may be redacted by impl)
     * @param float                $durationMs  wall-clock time in milliseconds
     */
    public function log(string $sql, array $bindings, float $durationMs): void;
}
