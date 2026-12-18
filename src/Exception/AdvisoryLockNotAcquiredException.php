<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── AdvisoryLockNotAcquiredException ─────────────────────────────────

/**
 * An advisory lock another session held past the timeout.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements TransactionException, one
 * `catch` for its block.
 * Family Runtime; code 5234 (OrmCode::AdvisoryLockNotAcquired).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$connection->acquireAdvisoryLock(42)` while another session holds
 * it past the timeout throws heldElsewhere(42).
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class AdvisoryLockNotAcquiredException extends RuntimeBase implements TransactionException
{
    /** The lock key another session held. */
    public private(set) int $lockKey = 0;

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::AdvisoryLockNotAcquired, message: $message, previous: $previous);
    }

    public static function heldElsewhere(int $lockKey): self
    {
        $failure = new self("Advisory lock {$lockKey} was not acquired before the timeout; another session holds it.");
        $failure->lockKey = $lockKey;

        return $failure;
    }
}
