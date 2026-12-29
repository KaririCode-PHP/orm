<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

use KaririCode\ORM\Exception\ValueNotConvertibleException;

// ── FloatConverter ───────────────────────────────────────────────────

/**
 * TypeConverter for 'float' and 'double': casts scalars to float both ways
 * and rejects arrays and objects (ValueNotConvertibleException).
 *
 * Preconditions: use DecimalConverter for money and other exact values.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Hydration\TypeConverter\FloatConverter;
 *
 * $converter = new FloatConverter();
 *
 * assert($converter->toPHP('1.5') === 1.5 && $converter->toDb(2) === 2.0);
 * ```
 *
 * References: SPEC-001 §14.
 *
 * @api
 */
final class FloatConverter implements TypeConverter
{
    #[\Override]
    public function toPHP(mixed $value): ?float
    {
        return $value !== null ? (float) ScalarValue::scalar($value, 'float') : null;
    }

    #[\Override]
    public function toDb(mixed $value): ?float
    {
        return $value !== null ? (float) ScalarValue::scalar($value, 'float') : null;
    }
}
