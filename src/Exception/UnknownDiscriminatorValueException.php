<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── UnknownDiscriminatorValueException ───────────────────────────────

/**
 * A row whose discriminator value the hierarchy's map lacks.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5349 (OrmCode::UnknownDiscriminatorValue).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$metadata->forRow($metadata->get(Root::class), ['type' =>
 * 'ghost'])` throws inColumn(Root::class, 'type').
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnknownDiscriminatorValueException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The column the failure concerns. */
    public private(set) string $column = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnknownDiscriminatorValue, message: $message, previous: $previous);
    }

    /** The value comes from a row: it is not repeated in the message (E-047). */
    public static function inColumn(string $class, string $column): self
    {
        $failure = new self("A row of {$class}'s table has a {$column} value its discriminator map lacks.");
        $failure->class = $class;
        $failure->column = $column;

        return $failure;
    }
}
