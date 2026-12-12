<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── HydrationException ───────────────────────────────────────────────

/**
 * A database value could not be turned into a PHP value, or a PHP value into a
 * database one, while hydrating or extracting an entity.
 *
 * Family Runtime; codes 5211–5215.
 *
 * Preconditions: messages name the type key, class and property, never the
 * value. unknownType() means the TypeRegistry has no converter for a #[Column]
 * type.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: a 'datetime_immutable' column holding 'not a date' makes hydration
 * throw typeConversionFailed().
 *
 * References: Spec V4.3.3 §8.4, E-047; SPEC-001 §13.
 *
 * @since 4.7.0
 *
 * @api
 */
final class HydrationException extends RuntimeBase implements OrmException
{
    public static function propertyNotWritable(string $class, string $property): self
    {
        return new self(OrmCode::PropertyNotWritable, "Cannot write {$class}::\${$property} during hydration.");
    }

    /** The value itself is not included in the message (E-047). */
    public static function typeConversionFailed(string $type, mixed $value, string $class, string $property): self
    {
        return new self(OrmCode::TypeConversionFailed, "Type converter '{$type}' could not convert the stored value of {$class}::\${$property}.");
    }

    public static function unknownType(string $type): self
    {
        return new self(OrmCode::UnknownType, "No TypeConverter registered for type '{$type}'. Register it in TypeRegistry.");
    }

    public static function unknownEnumCase(string $enumClass): self
    {
        return new self(OrmCode::UnknownEnumCase, "The stored value matches no case of {$enumClass}.");
    }

    /** An array, an object or a malformed value reached a converter; the value is not echoed (E-047). */
    public static function valueNotConvertible(string $type): self
    {
        return new self(OrmCode::ValueNotConvertible, "Type converter '{$type}' cannot convert a value of this kind.");
    }
}
