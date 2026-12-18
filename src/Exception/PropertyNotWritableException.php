<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── PropertyNotWritableException ─────────────────────────────────────

/**
 * A mapped property the hydrator cannot write.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements HydrationException, one
 * `catch` for its block.
 * Family Runtime; code 5211 (OrmCode::PropertyNotWritable).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$hydrator->hydrate($metadata, $row)` on a property it cannot
 * write throws during($class, $property).
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class PropertyNotWritableException extends RuntimeBase implements HydrationException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The mapped property the failure concerns. */
    public private(set) string $property = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::PropertyNotWritable, message: $message, previous: $previous);
    }

    public static function during(string $class, string $property): self
    {
        $failure = new self("Cannot write {$class}::\${$property} during hydration.");
        $failure->class = $class;
        $failure->property = $property;

        return $failure;
    }
}
