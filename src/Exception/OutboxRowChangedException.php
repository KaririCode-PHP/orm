<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── OutboxRowChangedException ────────────────────────────────────────

/**
 * The outbox relay could not record the delivery of the event it holds under a row lock.
 *
 * Preconditions: thrown before the operation changes anything it refuses.
 * Thread-safety: immutable once built.
 * Side effects: none.
 * Example: `throw OutboxRowChangedException::underLock();`
 * References: ADR-022, ADR-024.
 *
 * @api
 */
final class OutboxRowChangedException extends RuntimeBase implements TransactionException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::OutboxRowChanged, message: $message, previous: $previous);
    }

    public static function underLock(): self
    {
        return new self('The locked outbox row did not take its delivery state; the event stays pending.');
    }
}
