<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── UnknownPropertyException ─────────────────────────────────────────

/**
 * A property name the entity does not map.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements QueryDefinitionException, one
 * `catch` for its block.
 * Family Validation; code 5225 (OrmCode::UnknownProperty).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$bulk->update($orders, ['nope'])` throws named(Order::class,
 * 'nope').
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnknownPropertyException extends ValidationBase implements QueryDefinitionException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The mapped property the failure concerns. */
    public private(set) string $property = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnknownProperty, message: $message, previous: $previous);
    }

    public static function named(string $class, string $property): self
    {
        $failure = new self("{$class} has no mapped property " . self::quote($property) . '.');
        $failure->class = $class;
        $failure->property = $property;

        return $failure;
    }
}
