<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

// ── DecimalConverter ─────────────────────────────────────────────────

/**
 * TypeConverter for 'decimal', 'numeric' and 'money': keeps the value as a
 * numeric string both ways, never a float, so no precision is lost.
 *
 * Preconditions: arithmetic happens in the application, with bcmath, GMP or
 * a money library.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Hydration\TypeConverter\DecimalConverter;
 *
 * $converter = new DecimalConverter();
 *
 * assert($converter->toPHP('12345678901234567.89') === '12345678901234567.89');   // no float rounding
 * assert($converter->toDb(null) === null);
 * ```
 *
 * References: SPEC-001 §14.
 *
 * @api
 */
final class DecimalConverter implements TypeConverter
{
    #[\Override]
    public function toPHP(mixed $value): ?string
    {
        return $value !== null ? ScalarValue::string($value, 'decimal') : null;
    }

    #[\Override]
    public function toDb(mixed $value): ?string
    {
        return $value !== null ? ScalarValue::string($value, 'decimal') : null;
    }
}
