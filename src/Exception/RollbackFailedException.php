<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── RollbackFailedException ──────────────────────────────────────────

/**
 * A rollback the database refused; the database error is the previous
 * exception.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements TransactionException, one
 * `catch` for its block.
 * Family Runtime; code 5232 (OrmCode::RollbackFailed).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$connection->rollBack()` on a lost connection throws
 * byDatabase($e).
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class RollbackFailedException extends RuntimeBase implements TransactionException
{
    private function __construct(
        string $message,
        ?\Throwable $previous = null,
        public readonly ?\Throwable $cleanupFailure = null,
    ) {
        parent::__construct(errorCode: OrmCode::RollbackFailed, message: $message, previous: $previous);
    }

    public static function byDatabase(?\Throwable $previous = null): self
    {
        return new self(message: 'Transaction rollback failed.', previous: $previous);
    }

    public static function afterFailure(\Throwable $original, \Throwable $cleanupFailure): self
    {
        return new self(message: 'Transaction rollback failed while handling an earlier failure.', previous: $original, cleanupFailure: $cleanupFailure);
    }

}
