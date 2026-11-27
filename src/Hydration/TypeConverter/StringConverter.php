<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

// ── StringConverter ──────────────────────────────────────────────────

final class StringConverter implements TypeConverter
{
    public function toPHP(mixed $value): ?string
    {
        return $value !== null ? (string) $value : null;
    }

    public function toDb(mixed $value): ?string
    {
        return $value !== null ? (string) $value : null;
    }
}
