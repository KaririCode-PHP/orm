<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

use KaririCode\ORM\Exception\UnknownEnumCaseException;

// ── EnumConverter ────────────────────────────────────────────────────

/**
 * TypeConverter for one enum class, keyed by its class name: a pure enum is
 * stored as its case name, a backed enum as its value.
 *
 * toPHP() matches a case name first and, for a backed enum, falls back to
 * tryFrom(); an unmatched value throws UnknownEnumCaseException without
 * repeating it. ReadonlyHydrator registers one per enum type it meets.
 *
 * Preconditions: renaming a case of a pure enum changes the stored data's
 * meaning; migrate the column with it.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Hydration\TypeConverter\EnumConverter;
 *
 * enum OrderStatus: string
 * {
 *     case Open = 'open';
 *     case Shipped = 'shipped';
 * }
 *
 * $converter = new EnumConverter(OrderStatus::class);
 *
 * assert($converter->toPHP('shipped') === OrderStatus::Shipped);
 * assert($converter->toDb(OrderStatus::Open) === 'open');
 * ```
 *
 * References: Spec V4.3.3 §10; SPEC-001 §14.
 *
 * @template T of \UnitEnum
 *
 * @api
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
        $named = null;
        foreach (($this->enumClass)::cases() as $case) {
            if ($case instanceof \BackedEnum && (is_int($value) || is_string($value)) && (string) $case->value === (string) $value) {
                return $case;
            }
            if ($case->name === $value) {
                $named = $case;
            }
        }
        if ($named !== null) {
            return $named;
        }
        throw UnknownEnumCaseException::of($this->enumClass);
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
        throw UnknownEnumCaseException::of($this->enumClass);
    }
}
