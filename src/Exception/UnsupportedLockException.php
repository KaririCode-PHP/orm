<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

/**
 * Row locking requires PostgreSQL or MySQL with the requested lock mode.
 *
 * Preconditions: thrown before accepting an unsafe operation.
 * Thread-safety: immutable once built.
 * Side effects: none.
 * Example: `throw UnsupportedLockException::onDriver();`
 * References: ADR-022.
 *
 * @api
 */
final class UnsupportedLockException extends RuntimeBase implements TransactionException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: OrmCode::UnsupportedLock, message: $message);
    }

    public static function onDriver(): self
    {
        return new self('Row locking requires PostgreSQL or MySQL with the requested lock mode.');
    }
}
