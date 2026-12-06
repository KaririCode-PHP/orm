<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Runtime;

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
 */
final class QueryException extends \RuntimeException implements OrmException, Runtime
{
    /**
     * The driver message can contain row values (e.g. a duplicate key), so it is
     * kept only on the previous exception; the message carries the SQLSTATE.
     */
    public static function executionFailed(string $sql, string $sqlState, ?\Throwable $previous = null): self
    {
        return new self(message: "Query execution failed [SQLSTATE {$sqlState}]: {$sql}", code: 5221, previous: $previous);
    }
}
