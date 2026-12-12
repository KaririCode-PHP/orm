<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── TransactionException ─────────────────────────────────────────────

/**
 * A transaction primitive failed: COMMIT or ROLLBACK raised, no transaction
 * was open, an advisory lock timed out, or a reconnect was asked inside a
 * transaction.
 *
 * Family Runtime; codes 5231–5234 and 5236.
 *
 * Preconditions: commitFailed() and rollbackFailed() chain the PDOException;
 * after a failed COMMIT the transaction is gone, so callers check
 * inTransaction() before rolling back.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$connection->commit()` with no open transaction throws
 * noActiveTransaction().
 *
 * References: ADR-006; Spec V4.3.3 §8.4; SPEC-001 §6.1.
 *
 * @since 4.7.0
 *
 * @api
 */
final class TransactionException extends RuntimeBase implements OrmException
{
    public static function commitFailed(string $error, ?\Throwable $previous = null): self
    {
        return new self(errorCode: OrmCode::CommitFailed, message: 'Transaction commit failed.', previous: $previous);
    }

    public static function rollbackFailed(string $error, ?\Throwable $previous = null): self
    {
        return new self(errorCode: OrmCode::RollbackFailed, message: 'Transaction rollback failed.', previous: $previous);
    }

    public static function noActiveTransaction(): self
    {
        return new self(OrmCode::NoActiveTransaction, 'No active transaction.');
    }

    public static function advisoryLockNotAcquired(int $lockKey): self
    {
        return new self(OrmCode::AdvisoryLockNotAcquired, "Advisory lock {$lockKey} was not acquired before the timeout; another session holds it.");
    }

    public static function reconnectInsideTransaction(): self
    {
        return new self(OrmCode::ReconnectInsideTransaction, 'Cannot reconnect while a transaction is active: it would be silently discarded.');
    }
}
