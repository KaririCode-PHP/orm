<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

// ── DecimalConverter ─────────────────────────────────────────────────

/**
 * Converts NUMERIC/DECIMAL columns to PHP strings preserving full precision.
 *
 * Never casts to float — floating-point representation loses precision for
 * monetary and scientific values. Application code converts to bcmath/GMP
 * as needed.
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
