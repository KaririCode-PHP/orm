<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

// ── StringConverter ──────────────────────────────────────────────────

final class StringConverter implements TypeConverter
{
    #[\Override]
    public function toPHP(mixed $value): ?string
    {
        return $value !== null ? ScalarValue::string($value, 'string') : null;
    }

    #[\Override]
    public function toDb(mixed $value): ?string
    {
        return $value !== null ? ScalarValue::string($value, 'string') : null;
    }
}
