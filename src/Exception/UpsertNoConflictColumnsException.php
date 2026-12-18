<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── UpsertNoConflictColumnsException ─────────────────────────────────

/**
 * An upsert without a conflict column.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements QueryDefinitionException, one
 * `catch` for its block.
 * Family Validation; code 5226 (OrmCode::UpsertNoConflictColumns).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$bulk->upsert($orders, conflictColumns: [])` throws
 * forEntity(Order::class).
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UpsertNoConflictColumnsException extends ValidationBase implements QueryDefinitionException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UpsertNoConflictColumns, message: $message, previous: $previous);
    }

    public static function forEntity(string $class): self
    {
        $failure = new self("Upsert for {$class} needs at least one conflict column.");
        $failure->class = $class;

        return $failure;
    }
}
