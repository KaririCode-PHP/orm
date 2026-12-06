<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

// ── UuidConverter ────────────────────────────────────────────────────

/**
 * Passes UUIDs as strings. PostgreSQL accepts both uuid and varchar(36).
 *
 * No normalisation is applied — the application layer is responsible for
 * generating valid UUIDs (e.g. UUIDv7 via a custom generator).
 */
final class UuidConverter implements TypeConverter
{
    #[\Override]
    public function toPHP(mixed $value): ?string
    {
        return $value !== null ? ScalarValue::string($value, 'uuid') : null;
    }

    #[\Override]
    public function toDb(mixed $value): ?string
    {
        return $value !== null ? ScalarValue::string($value, 'uuid') : null;
    }
}
