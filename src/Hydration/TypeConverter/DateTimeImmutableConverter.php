<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration\TypeConverter;

use KaririCode\ORM\Exception\HydrationException;

// ── DateTimeImmutableConverter ───────────────────────────────────────

/**
 * TypeConverter for the datetime family ('datetime', 'datetime_immutable',
 * 'timestamp', 'timestamptz' …): DateTimeImmutable in PHP, 'Y-m-d H:i:s.u'
 * text in the database.
 *
 * toPHP() parses that format in the default timezone and falls back to the
 * DateTimeImmutable constructor, which also reads offsets such as
 * PostgreSQL's '+00'. toDb() formats the value's wall-clock time with no
 * offset and no conversion to UTC.
 *
 * Preconditions: keep one timezone for every datetime the application
 * writes (UTC is the sane choice, as default_timezone): a value in another
 * zone is stored as its local time. A property typed DateTime (mutable)
 * cannot receive the DateTimeImmutable this returns.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $converter->toDb(new \DateTimeImmutable('2026-12-06 10:00'));
 *     // '2026-12-06 10:00:00.000000'
 *
 * References: SPEC-001 §14.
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
