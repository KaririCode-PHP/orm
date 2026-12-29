<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration\TypeConverter;

use KaririCode\ORM\Exception\ValueNotConvertibleException;

// ── DateTimeImmutableConverter ───────────────────────────────────────

/**
 * TypeConverter for the datetime family ('datetime', 'datetime_immutable',
 * 'timestamp', 'timestamptz' …): DateTimeImmutable in PHP, 'Y-m-d H:i:s.u'
 * text in the database.
 *
 * Every value is stored as UTC. toDb() converts the instant to UTC before
 * formatting it, so two values of one instant in different zones store the
 * same text. toPHP() reads text without an offset as UTC and converts text
 * with one (PostgreSQL's '+00', '-03:00') to UTC, so what it returns is
 * always in UTC whatever default_timezone says.
 *
 * Preconditions: the column holds UTC (Connection sets the session time zone
 * to UTC, so NOW() defaults agree). A property typed DateTime (mutable)
 * cannot receive the DateTimeImmutable this returns.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Hydration\TypeConverter\DateTimeImmutableConverter;
 *
 * $converter = new DateTimeImmutableConverter();
 * $local = new DateTimeImmutable('2026-12-06 10:00', new DateTimeZone('America/Fortaleza'));
 *
 * assert($converter->toDb($local) === '2026-12-06 13:00:00.000000');
 * assert($converter->toPHP('2026-12-06 13:00:00.000000')->getTimezone()->getName() === 'UTC');
 * ```
 *
 * References: SPEC-001 §6.1, §14; PostgreSQL manual §8.5.1.3 (input
 * without a zone is read in the session TimeZone).
 *
 * @api
 */
final class DateTimeImmutableConverter implements TypeConverter
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    /** A stored value without an offset is UTC; one with an offset is converted to UTC. */
    #[\Override]
    public function toPHP(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $text   = ScalarValue::string($value, 'datetime');
        $utc    = new \DateTimeZone('UTC');
        $parsed = \DateTimeImmutable::createFromFormat(format: self::FORMAT, datetime: $text, timezone: $utc);
        if ($parsed !== false) {
            return $parsed;
        }

        try {
            // The timezone argument applies only when the text names none
            return (new \DateTimeImmutable($text, $utc))->setTimezone($utc);
        } catch (\Exception) {
            throw ValueNotConvertibleException::byType('datetime');
        }
    }

    /** The instant as UTC wall-clock time: the connection's session runs in UTC. */
    #[\Override]
    public function toDb(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
        }
        return ScalarValue::string($value, 'datetime');
    }
}
