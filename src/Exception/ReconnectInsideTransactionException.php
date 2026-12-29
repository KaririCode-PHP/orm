<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── ReconnectInsideTransactionException ──────────────────────────────

/**
 * A reconnect asked while a transaction is open, which would discard it.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements TransactionException, one
 * `catch` for its block.
 * Family Runtime; code 5236 (OrmCode::ReconnectInsideTransaction).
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
 * use KaririCode\ORM\Exception\ReconnectInsideTransactionException;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->beginTransaction();
 *
 * try {
 *     $db->reconnect();
 * } catch (ReconnectInsideTransactionException $refused) {
 * }
 * assert(isset($refused));
 * assert($db->inTransaction());
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class ReconnectInsideTransactionException extends RuntimeBase implements TransactionException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::ReconnectInsideTransaction, message: $message, previous: $previous);
    }

    public static function wouldDiscard(): self
    {
        return new self('Cannot reconnect while a transaction is active: it would be silently discarded.');
    }
}
