<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

use KaririCode\ORM\Exception\HydrationException;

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

    #[\Override]
    public function toPHP(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $text   = ScalarValue::string($value, 'datetime');
        $parsed = \DateTimeImmutable::createFromFormat(self::FORMAT, $text);
        if ($parsed !== false) {
            return $parsed;
        }

        try {
            return new \DateTimeImmutable($text);
        } catch (\Exception) {
            throw HydrationException::valueNotConvertible('datetime');
        }
    }

    #[\Override]
    public function toDb(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(self::FORMAT);
        }
        return ScalarValue::string($value, 'datetime');
    }
}
