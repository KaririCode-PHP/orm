<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── EntityAlreadyDeletedException ────────────────────────────────────

/**
 * A soft delete of an entity that is already soft-deleted.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements SoftDeleteException, one
 * `catch` for its block.
 * Family Configuration; code 5251 (OrmCode::EntityAlreadyDeleted).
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
 * use KaririCode\ORM\Exception\EntityAlreadyDeletedException;
 *
 * final class Post {}
 *
 * // Reserved: the ORM does not raise it yet; an application's own soft-delete guard can.
 * try {
 *     throw EntityAlreadyDeletedException::of(Post::class, 42);
 * } catch (EntityAlreadyDeletedException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->id === 42);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class EntityAlreadyDeletedException extends ConfigurationBase implements SoftDeleteException
{
    /** The entity class the failure concerns. */
    public private(set) string $entityClass = '';

    /** The identifier of the entity. */
    public private(set) mixed $id = null;

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::EntityAlreadyDeleted, message: $message, previous: $previous);
    }

    public static function of(string $entityClass, mixed $id): self
    {
        $failure = new self("The {$entityClass} entity is already soft-deleted.");
        $failure->entityClass = $entityClass;
        $failure->id = $id;

        return $failure;
    }
}
