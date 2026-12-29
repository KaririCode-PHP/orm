<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── NoActiveTransactionException ─────────────────────────────────────

/**
 * A call that needs an open transaction, made with none active: a commit, a
 * rollback, a callback bound to the commit, a row lock or an outbox write.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements TransactionException, one
 * `catch` for its block.
 * Family Runtime; code 5233 (OrmCode::NoActiveTransaction).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Exception\NoActiveTransactionException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 *
 * try {
 *     $db->commit();   // beginTransaction() was never called
 * } catch (NoActiveTransactionException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::NoActiveTransaction->value);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class NoActiveTransactionException extends RuntimeBase implements TransactionException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::NoActiveTransaction, message: $message, previous: $previous);
    }

    /** A commit, a rollback, a callback of the commit or `AbstractRepository::lock()`. */
    public static function toEnd(): self
    {
        return new self('This call needs an open transaction, and none is active.');
    }

    public static function requiredForOutbox(): self
    {
        return new self('Writing to the outbox requires an active transaction.');
    }
}
