<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── QueryLogger ──────────────────────────────────────────────────────

/**
 * Observer of every statement Connection runs: SQL, bindings and duration
 * in milliseconds, logged after the statement completes.
 *
 * Pass one to the Connection constructor; without one nothing is logged and
 * nothing is measured beyond hrtime(). The package ships InMemoryQueryLogger,
 * which keeps the statements, and ApplicationLogQueryLogger, which writes them
 * to the application's PSR-3 logger.
 *
 * Preconditions: bindings may hold personal data or secrets; an
 * implementation that persists them must redact.
 *
 * Thread-safety: implementation-defined; called synchronously.
 *
 * Side effects: implementation-defined.
 *
 * Example: `new Connection($config, queryLogger: new InMemoryQueryLogger())`
 *
 * References: SPEC-001 §6.1.
 *
 * @api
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
