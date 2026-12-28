<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── UnknownTypeException ─────────────────────────────────────────────

/**
 * A column type no TypeConverter is registered for.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements HydrationException, one
 * `catch` for its block.
 * Family Runtime; code 5213 (OrmCode::UnknownType).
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
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Exception\UnknownTypeException;
 *
 * try {
 *     (new TypeRegistry())->get('point');
 * } catch (UnknownTypeException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->type === 'point');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnknownTypeException extends RuntimeBase implements HydrationException
{
    /** The type the failure concerns. */
    public private(set) string $type = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnknownType, message: $message, previous: $previous);
    }

    public static function named(string $type): self
    {
        $failure = new self("No TypeConverter registered for type '{$type}'. Register it in TypeRegistry.");
        $failure->type = $type;

        return $failure;
    }
}
