<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── RetryNotAllowedException ─────────────────────────────────────────

/**
 * retryTransaction() refused: the session was not clean, or the attempts were out of range.
 *
 * Preconditions: thrown before the operation changes anything it refuses.
 * Thread-safety: immutable once built.
 * Side effects: none.
 * Example: `throw RetryNotAllowedException::insideWork();`
 * References: ADR-022, ADR-024.
 *
 * @api
 */
final class RetryNotAllowedException extends RuntimeBase implements TransactionException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::RetryNotAllowed, message: $message, previous: $previous);
    }

    public static function insideWork(): self
    {
        return new self('retryTransaction() runs only outside a transaction and with no pending changes.');
    }

    public static function attemptsOutOfRange(): self
    {
        return new self('retryTransaction() takes from 1 to 10 attempts.');
    }
}
