<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── CompositeKeyNotSupportedException ────────────────────────────────

/**
 * An operation that does not take composite-key entities.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements QueryDefinitionException, one
 * `catch` for its block.
 * Family Validation; code 5228 (OrmCode::CompositeKeyNotSupported).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$repository->paginate(null, 20)` on a composite-key entity throws
 * inOperation('paginate', OrderLine::class).
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class CompositeKeyNotSupportedException extends ValidationBase implements QueryDefinitionException
{
    /** The operation that does not take composite keys. */
    public private(set) string $operation = '';

    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::CompositeKeyNotSupported, message: $message, previous: $previous);
    }

    public static function inOperation(string $operation, string $class): self
    {
        $failure = new self("{$operation}() does not support composite-key entities ({$class}).");
        $failure->operation = $operation;
        $failure->class = $class;

        return $failure;
    }
}
