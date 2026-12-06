<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Runtime;

// ── HydrationException ───────────────────────────────────────────────

/**
 * A database row could not be turned into an entity.
 *
 * Family: Contract\Exception\Runtime (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
 *
 * @since 4.7.0
 */
final class HydrationException extends \RuntimeException implements OrmException, Runtime
{
    public static function propertyNotWritable(string $class, string $property): self
    {
        return new self("Cannot write {$class}::\${$property} during hydration.", 5211);
    }

    /** The value itself is not included in the message (E-047). */
    public static function typeConversionFailed(string $type, mixed $value, string $class, string $property): self
    {
        return new self(
            "Type converter '{$type}' could not convert the stored value of {$class}::\${$property}.",
            5212,
        );
    }

    public static function unknownType(string $type): self
    {
        return new self("No TypeConverter registered for type '{$type}'. Register it in TypeRegistry.", 5213);
    }

    public static function unknownEnumCase(string $enumClass): self
    {
        return new self("The stored value matches no case of {$enumClass}.", 5214);
    }

    /** An array, an object or a malformed value reached a converter; the value is not echoed (E-047). */
    public static function valueNotConvertible(string $type): self
    {
        return new self("Type converter '{$type}' cannot convert a value of this kind.", 5215);
    }
}
