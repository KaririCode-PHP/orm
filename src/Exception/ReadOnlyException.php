<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── ReadOnlyException ────────────────────────────────────────────────

/**
 * persist(), save() of a known entity, remove() or forceDelete() was called on
 * an entity declared #[Entity(readOnly: true)].
 *
 * Family Runtime; code 5261.
 *
 * Preconditions: thrown when the change is staged, before any SQL.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$session->persist(new CountryView(...))` throws
 * mutationNotAllowed().
 *
 * References: Spec V4.3.3 §8.4, E-047; SPEC-001 §13.
 *
 * @since 4.7.0
 *
 * @api
 */
final class ReadOnlyException extends RuntimeBase implements OrmException
{
    /** The entity class the failure concerns. */
    public private(set) string $entityClass = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::ReadOnlyMutation, message: $message, previous: $previous);
    }

    public static function mutationNotAllowed(string $entityClass): self
    {
        $failure = new self("Cannot persist or remove {$entityClass}: the entity is declared readOnly.");
        $failure->entityClass = $entityClass;

        return $failure;
    }
}
