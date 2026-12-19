<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── BatchInsertMismatchException ─────────────────────────────────────

/**
 * The Unit of Work grouped INSERT affected fewer rows than it carried.
 *
 * Preconditions: thrown before the operation changes anything it refuses.
 * Thread-safety: immutable once built.
 * Side effects: none.
 * Example: `throw BatchInsertMismatchException::rowsMissing();`
 * References: ADR-022, ADR-024.
 *
 * @api
 */
final class BatchInsertMismatchException extends RuntimeBase implements OrmException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::BatchInsertMismatch, message: $message, previous: $previous);
    }

    public static function rowsMissing(): self
    {
        return new self('The grouped INSERT of the flush wrote fewer rows than it sent; the transaction rolls back.');
    }
}
