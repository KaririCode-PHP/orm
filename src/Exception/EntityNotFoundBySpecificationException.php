<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\NotFoundException as NotFoundBase;

// ── EntityNotFoundBySpecificationException ───────────────────────────

/**
 * No entity of the class matches the specification.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements EntityNotFoundException, one
 * `catch` for its block.
 * Family NotFound; code 5242 (OrmCode::EntityNotFoundBySpecification).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Exception\EntityNotFoundBySpecificationException;
 *
 * final class Order {}
 *
 * $overdue = [];   // what a repository method that needs one match found
 *
 * try {
 *     $overdue[0] ?? throw EntityNotFoundBySpecificationException::matching(Order::class);
 * } catch (EntityNotFoundBySpecificationException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->class === Order::class);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class EntityNotFoundBySpecificationException extends NotFoundBase implements EntityNotFoundException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::EntityNotFoundBySpecification, message: $message, previous: $previous);
    }

    public static function matching(string $class): self
    {
        $failure = new self("No {$class} entity matched the given specification.");
        $failure->class = $class;

        return $failure;
    }
}
