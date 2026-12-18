<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── QueryException ───────────────────────────────────────────────────

/**
 * A statement failed in the database, after any retries Connection was allowed
 * to make.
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
 * Example: a violated UNIQUE constraint makes `$connection->execute($sql,
 * $bindings)` throw executionFailed().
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
}
