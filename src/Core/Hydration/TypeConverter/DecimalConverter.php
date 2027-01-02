<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

// ── DecimalConverter ─────────────────────────────────────────────────

/**
 * TypeConverter for 'decimal', 'numeric' and 'money': keeps the value as a
 * numeric string both ways, never a float, so no precision is lost. SQLite is
 * the exception: it stores a decimal as a float, of which 15 digits are kept,
 * and no zeros at the end.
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
        if (is_float($value) && is_finite($value)) {
            return self::digitsOf($value);
        }

        return $value !== null ? ScalarValue::string($value, 'decimal') : null;
    }

    #[\Override]
    public function toDb(mixed $value): ?string
    {
        return $value !== null ? ScalarValue::string($value, 'decimal') : null;
    }

    /** SQLite keeps a decimal as a float, which holds 15 digits. PHP writes 14 of them, or an exponent. */
    private static function digitsOf(float $value): string
    {
        $magnitude = $value === 0.0 ? 0 : (int) floor(log10(abs($value)));
        $digits    = number_format(num: $value, decimals: max(0, 14 - $magnitude), decimal_separator: '.', thousands_separator: '');

        return str_contains($digits, '.') ? rtrim(rtrim($digits, '0'), '.') : $digits;
    }
}
