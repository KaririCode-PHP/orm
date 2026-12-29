<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── QueryException ───────────────────────────────────────────────────

/**
 * A statement failed in the database, after any retries Connection was allowed
 * to make, or was not sent because the database had given up its transaction.
 *
 * Family Runtime; code 5221.
 *
 * Preconditions: the message carries the SQLSTATE and the SQL text with its
 * placeholders, not the bound values; the PDOException is chained as previous.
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
 * use KaririCode\ORM\Exception\QueryException;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE customers (email TEXT UNIQUE)');
 * $db->execute("INSERT INTO customers VALUES ('ana@shop.example')");
 *
 * try {
 *     $db->execute('INSERT INTO customers VALUES (:email)', ['email' => 'ana@shop.example']);
 * } catch (QueryException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->sqlState === '23000');
 * ```
 *
 * References: Spec V4.3.3 §8.4, E-047; SPEC-001 §6.1.
 *
 * @since 4.7.0
 *
 * @api
 */
final class QueryException extends RuntimeBase implements OrmException
{
    /** The statement as the ORM wrote it, with placeholders. */
    public private(set) string $sql = '';

    /** The SQLSTATE the driver reported. */
    public private(set) string $sqlState = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::QueryExecutionFailed, message: $message, previous: $previous);
    }

    /**
     * The driver message can contain row values (e.g. a duplicate key), so it is
     * kept only on the previous exception; the message carries the SQLSTATE.
     */
    public static function executionFailed(string $sql, string $sqlState, ?\Throwable $previous = null): self
    {
        $failure = new self(message: "Query execution failed [SQLSTATE {$sqlState}]: {$sql}", previous: $previous);
        $failure->sql = $sql;
        $failure->sqlState = $sqlState;

        return $failure;
    }

    /**
     * A statement that was not sent: the database gave up the transaction at
     * an earlier one, whose failure is the previous exception (ADR-026). The
     * SQLSTATE is the one of PostgreSQL for it, in_failed_sql_transaction.
     *
     * @internal
     */
    public static function inAbortedTransaction(string $sql, self $cause): self
    {
        $refusal = new self(message: "Query not sent [SQLSTATE 25P02]: the database gave up its transaction at an earlier failure: {$sql}", previous: $cause);
        $refusal->sql = $sql;
        $refusal->sqlState = '25P02';

        return $refusal;
    }
}
