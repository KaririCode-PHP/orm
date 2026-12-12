<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── SpecificationException ───────────────────────────────────────────

/**
 * A specification was built with a field or value it does not support; for
 * application specifications, the ORM itself never throws it.
 *
 * Family Validation; codes 5301–5302.
 *
 * Preconditions: invalidValue() never repeats the value.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `throw SpecificationException::unsupportedField(OrderSpec::class,
 * 'color');`
 *
 * References: ADR-004; Spec V4.3.3 §8.4, E-047.
 *
 * @since 4.7.0
 *
 * @api
 */
final class SpecificationException extends ValidationBase implements OrmException
{
    public static function unsupportedField(string $class, string $field): self
    {
        return new self(OrmCode::UnsupportedSpecificationField, "{$class} specifications do not support the field " . self::quote($field) . '.');
    }

    /** The rejected value is not echoed (E-047). */
    public static function invalidValue(string $field, mixed $value): self
    {
        return new self(OrmCode::InvalidSpecificationValue, 'Invalid value for specification field ' . self::quote($field) . '.');
    }
}
