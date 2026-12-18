<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── CursorRequiresOrderByException ───────────────────────────────────

/**
 * Cursor pagination without an ORDER BY or cursor columns.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements QueryDefinitionException, one
 * `catch` for its block.
 * Family Validation; code 5223 (OrmCode::CursorRequiresOrderBy).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$query->cursorPaginate(20)` on a ReadModelQuery without orderBy()
 * throws missing().
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class CursorRequiresOrderByException extends ValidationBase implements QueryDefinitionException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::CursorRequiresOrderBy, message: $message, previous: $previous);
    }

    public static function missing(): self
    {
        return new self('Cursor pagination needs an ORDER BY (or explicit cursor columns).');
    }
}
