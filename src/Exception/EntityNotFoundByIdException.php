<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\NotFoundException as NotFoundBase;

// ── EntityNotFoundByIdException ──────────────────────────────────────

/**
 * No entity of the class has the identifier asked for.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements EntityNotFoundException, one
 * `catch` for its block.
 * Family NotFound; code 5241 (OrmCode::EntityNotFoundById).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$repository->get(42)` with no row 42 throws forId(Order::class,
 * 42).
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class EntityNotFoundByIdException extends NotFoundBase implements EntityNotFoundException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The identifier of the entity. */
    public private(set) mixed $id = null;

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::EntityNotFoundById, message: $message, previous: $previous);
    }

    /** The identifier is not echoed (E-047). */
    public static function forId(string $class, mixed $id): self
    {
        $failure = new self("No {$class} entity exists with the requested identifier.");
        $failure->class = $class;
        $failure->id = $id;

        return $failure;
    }
}
