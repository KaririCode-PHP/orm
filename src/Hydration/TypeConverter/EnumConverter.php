<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

use KaririCode\ORM\Exception\HydrationException;

// ── EnumConverter ────────────────────────────────────────────────────

/**
 * Converts between PHP pure enum cases and their DB name strings.
 *
 * Backed enums are prohibited in ARFA 1.3 contracts. This converter resolves
 * by case name for pure enums and falls back to ::from() for backed enums to
 * allow legacy-compatibility bridges.
 *
 * @template T of \UnitEnum
 */
final class EnumConverter implements TypeConverter
{
    /** @param class-string<T> $enumClass */
    public function __construct(private readonly string $enumClass) {}

    #[\Override]
    public function toPHP(mixed $value): ?\UnitEnum
    {
        if ($value === null) {
            return null;
        }
        foreach (($this->enumClass)::cases() as $case) {
            if ($case->name === $value) {
                return $case;
            }
        }
        if (is_a($this->enumClass, \BackedEnum::class, true) && (is_int($value) || is_string($value))) {
            return ($this->enumClass)::tryFrom($value) ?? throw HydrationException::unknownEnumCase($this->enumClass);
        }
        throw HydrationException::unknownEnumCase($this->enumClass);
    }

    #[\Override]
    public function toDb(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }
        throw HydrationException::unknownEnumCase($this->enumClass);
    }
}
