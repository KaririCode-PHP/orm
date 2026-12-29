<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── MigrationInTransactionException ──────────────────────────────────

/**
 * A MySQL migration run started inside an open transaction.
 *
 * Preconditions: thrown before the operation changes anything it refuses.
 * Thread-safety: immutable once built.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Exception\MigrationInTransactionException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * // MigrationExecutor raises it on MySQL, so the factory stands in for the server here
 * try {
 *     throw MigrationInTransactionException::onMySql();
 * } catch (MigrationInTransactionException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::MigrationInTransaction->value);
 * ```
 *
 * References: ADR-022, ADR-024.
 *
 * @api
 */
final class MigrationInTransactionException extends RuntimeBase implements MigrationException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MigrationInTransaction, message: $message, previous: $previous);
    }

    public static function onMySql(): self
    {
        return new self('MySQL migrations take their lock outside a transaction; commit or roll back first.');
    }
}
