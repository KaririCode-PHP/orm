<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

// ── JsonConverter ────────────────────────────────────────────────────

/**
 * Converts between PHP arrays/objects and JSON strings.
 *
 * Maps to PostgreSQL JSONB / JSON columns. Always uses JSON_THROW_ON_ERROR —
 * silent serialisation failures are unacceptable in domain persistence.
 */
final class JsonConverter implements TypeConverter
{
    #[\Override]
    public function toPHP(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        return json_decode(ScalarValue::string($value, 'json'), true, 512, JSON_THROW_ON_ERROR);
    }

    #[\Override]
    public function toDb(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
