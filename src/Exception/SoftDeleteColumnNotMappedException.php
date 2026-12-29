<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── SoftDeleteColumnNotMappedException ───────────────────────────────

/**
 * A #[SoftDeletable] column that no #[Column] maps.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5209 (OrmCode::SoftDeleteColumnNotMapped).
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
 * use KaririCode\ORM\Exception\SoftDeleteColumnNotMappedException;
 *
 * final class Post {}
 *
 * // Reserved: the ORM does not raise it yet, so only its factory builds one.
 * try {
 *     throw SoftDeleteColumnNotMappedException::on(Post::class, 'deleted_at');
 * } catch (SoftDeleteColumnNotMappedException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->column === 'deleted_at');
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class SoftDeleteColumnNotMappedException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The column the failure concerns. */
    public private(set) string $column = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::SoftDeleteColumnNotMapped, message: $message, previous: $previous);
    }

    public static function on(string $class, string $column): self
    {
        $failure = new self("{$class}: soft-delete column '{$column}' has no #[Column] mapping.");
        $failure->class = $class;
        $failure->column = $column;

        return $failure;
    }
}
