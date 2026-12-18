<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── UnknownIndexColumnException ──────────────────────────────────────

/**
 * An #[Index] that names a column the entity does not map.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5345 (OrmCode::UnknownIndexColumn).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$metadata->get(Order::class)` with #[Index(columns: ['nope'])]
 * throws named(Order::class, 'nope').
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnknownIndexColumnException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The column the failure concerns. */
    public private(set) string $column = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnknownIndexColumn, message: $message, previous: $previous);
    }

    /** The column is a name from the mapping, not request data. */
    public static function named(string $class, string $column): self
    {
        $failure = new self("{$class}: #[Index] names column '{$column}', which is not mapped.");
        $failure->class = $class;
        $failure->column = $column;

        return $failure;
    }
}
