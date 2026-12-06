<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

// ── IntConverter ─────────────────────────────────────────────────────

final class IntConverter implements TypeConverter
{
    #[\Override]
    public function toPHP(mixed $value): ?int
    {
        return $value !== null ? (int) ScalarValue::scalar($value, 'int') : null;
    }

    #[\Override]
    public function toDb(mixed $value): ?int
    {
        return $value !== null ? (int) ScalarValue::scalar($value, 'int') : null;
    }
}
