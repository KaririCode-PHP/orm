<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── EntityNotSoftDeletableException ──────────────────────────────────

/**
 * A soft delete or restore of an entity without #[SoftDeletable].
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements SoftDeleteException, one
 * `catch` for its block.
 * Family Configuration; code 5253 (OrmCode::EntityNotSoftDeletable).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$session->restore($user)` on an entity without #[SoftDeletable]
 * throws on(User::class).
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class EntityNotSoftDeletableException extends ConfigurationBase implements SoftDeleteException
{
    /** The entity class the failure concerns. */
    public private(set) string $entityClass = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::EntityNotSoftDeletable, message: $message, previous: $previous);
    }

    public static function on(string $entityClass): self
    {
        $failure = new self("{$entityClass} is not #[SoftDeletable].");
        $failure->entityClass = $entityClass;

        return $failure;
    }
}
