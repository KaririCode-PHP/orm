<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

// ── DateTimeImmutableConverter ───────────────────────────────────────

/**
 * Converts between DateTimeImmutable and ISO 8601 strings.
 *
 * PostgreSQL TIMESTAMPTZ columns return ISO strings via PDO. All datetimes
 * are stored in UTC — timezone information from the DB value is preserved.
 */
final class DateTimeImmutableConverter implements TypeConverter
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    public function toPHP(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        return \DateTimeImmutable::createFromFormat(self::FORMAT, $value)
            ?: new \DateTimeImmutable($value);
    }

    public function toDb(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(self::FORMAT);
        }
        return (string) $value;
    }
}
