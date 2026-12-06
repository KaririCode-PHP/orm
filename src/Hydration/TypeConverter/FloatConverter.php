<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

// ── FloatConverter ───────────────────────────────────────────────────

final class FloatConverter implements TypeConverter
{
    public function toPHP(mixed $value): ?float
    {
        return $value !== null ? (float) ScalarValue::scalar($value, 'float') : null;
    }

    public function toDb(mixed $value): ?float
    {
        return $value !== null ? (float) ScalarValue::scalar($value, 'float') : null;
    }
}
