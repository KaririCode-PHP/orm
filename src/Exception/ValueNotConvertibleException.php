<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── ValueNotConvertibleException ─────────────────────────────────────

/**
 * A value of a kind its type converter does not convert.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements HydrationException, one
 * `catch` for its block.
 * Family Runtime; code 5215 (OrmCode::ValueNotConvertible).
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
 * use KaririCode\ORM\Core\Hydration\TypeConverter\DateTimeImmutableConverter;
 * use KaririCode\ORM\Exception\ValueNotConvertibleException;
 *
 * try {
 *     (new DateTimeImmutableConverter())->toPHP([]);
 * } catch (ValueNotConvertibleException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->type === 'datetime');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class ValueNotConvertibleException extends RuntimeBase implements HydrationException
{
    /** The type the failure concerns. */
    public private(set) string $type = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::ValueNotConvertible, message: $message, previous: $previous);
    }

    /** An array, an object or a malformed value reached a converter; the value is not echoed (E-047). */
    public static function byType(string $type): self
    {
        $failure = new self("Type converter '{$type}' cannot convert a value of this kind.");
        $failure->type = $type;

        return $failure;
    }
}
