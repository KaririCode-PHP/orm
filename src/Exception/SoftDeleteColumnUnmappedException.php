<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── SoftDeleteColumnUnmappedException ────────────────────────────────

/**
 * A soft-delete column that the entity does not map.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements SoftDeleteException, one
 * `catch` for its block.
 * Family Configuration; code 5252 (OrmCode::SoftDeleteColumnUnmapped).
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
 * use KaririCode\ORM\Exception\SoftDeleteColumnUnmappedException;
 *
 * final class Post {}
 *
 * // Reserved: the ORM does not raise it yet, so only its factory builds one.
 * try {
 *     throw SoftDeleteColumnUnmappedException::on(Post::class, 'deleted_at');
 * } catch (SoftDeleteColumnUnmappedException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->column === 'deleted_at');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class SoftDeleteColumnUnmappedException extends ConfigurationBase implements SoftDeleteException
{
    /** The entity class the failure concerns. */
    public private(set) string $entityClass = '';

    /** The column the failure concerns. */
    public private(set) string $column = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::SoftDeleteColumnUnmapped, message: $message, previous: $previous);
    }

    public static function on(string $entityClass, string $column): self
    {
        $failure = new self("{$entityClass}: soft-delete column '{$column}' is not mapped.");
        $failure->entityClass = $entityClass;
        $failure->column = $column;

        return $failure;
    }
}
