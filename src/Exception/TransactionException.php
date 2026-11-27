<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Runtime;

// ── TransactionException ─────────────────────────────────────────────

/**
 * A transaction or advisory-lock operation failed.
 *
 * Family: Contract\Exception\Runtime (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
 *
 * @since 4.7.0
 */
final class TransactionException extends \RuntimeException implements OrmException, Runtime
{
    public static function commitFailed(string $error, ?\Throwable $previous = null): self
    {
        return new self('Transaction commit failed.', 5231, $previous);
    }

    public static function rollbackFailed(string $error, ?\Throwable $previous = null): self
    {
        return new self('Transaction rollback failed.', 5232, $previous);
    }

    public static function noActiveTransaction(): self
    {
        return new self('No active transaction.', 5233);
    }

    public static function advisoryLockNotAcquired(int $lockKey): self
    {
        return new self(
            "Advisory lock {$lockKey} was not acquired before the timeout; another session holds it.",
            5234,
        );
    }

    public static function reconnectInsideTransaction(): self
    {
        return new self(
            'Cannot reconnect while a transaction is active: it would be silently discarded.',
            5236,
        );
    }
}
