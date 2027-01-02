<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Hydration;

use KaririCode\ORM\Core\Hydration\TypeConverter\BoolConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\DateTimeImmutableConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\DecimalConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\EnumConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\IntConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\JsonConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\StringConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\UuidConverter;
use KaririCode\ORM\Exception\ValueNotConvertibleException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── TypeConverterTest ────────────────────────────────────────────────

final class TypeConverterTest extends TestCase
{
    // ── StringConverter ──────────────────────────────────────────────────

    #[Test]
    public function stringConverterNullable(): void
    {
        $c = new StringConverter();
        self::assertNull($c->toPHP(null));
        self::assertNull($c->toDb(null));
    }

    #[Test]
    public function stringConverterCasts(): void
    {
        $c = new StringConverter();
        self::assertSame('42', $c->toPHP(42));
        // PHP canonical cast — the same value PDO binds for a bool in a string column
        self::assertSame('1', $c->toDb(true));
        self::assertNull($c->toDb(null));
    }

    // ── BoolConverter ────────────────────────────────────────────────────

    #[Test]
    public function boolConverterPostgresFormat(): void
    {
        $c = new BoolConverter();
        self::assertTrue($c->toPHP('t'));
        self::assertFalse($c->toPHP('f'));
        self::assertNull($c->toPHP(null));
    }

    /** SQLite and MySQL store a boolean as a number, which some drivers give as text. */
    #[Test]
    #[TestWith([1, true])]
    #[TestWith(['1', true])]
    #[TestWith([0, false])]
    #[TestWith(['0', false])]
    public function boolConverterNumbers(int|string $stored, bool $expected): void
    {
        $c = new BoolConverter();
        self::assertSame($expected, $c->toPHP($stored));
        self::assertSame($expected, $c->toDb($stored));
    }

    // ── IntConverter ─────────────────────────────────────────────────────

    #[Test]
    public function intConverterCasts(): void
    {
        $c = new IntConverter();
        self::assertSame(42, $c->toPHP('42'));
        self::assertSame(42, $c->toDb('42'));
        self::assertNull($c->toPHP(null));
    }

    // ── UuidConverter ────────────────────────────────────────────────────

    #[Test]
    public function uuidPassthrough(): void
    {
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $c    = new UuidConverter();
        self::assertSame($uuid, $c->toPHP($uuid));
        self::assertSame($uuid, $c->toDb($uuid));
    }

    #[Test]
    public function aStrictUuidIsAUuidOrNothing(): void
    {
        $strict = new UuidConverter(strict: true);
        $uuid   = '0198B2C4-1111-7222-8333-444455556666';
        self::assertSame($uuid, $strict->toPHP($uuid));
        self::assertSame($uuid, $strict->toDb($uuid));
        self::assertNull($strict->toDb(null));

        foreach (["{$uuid}\n", 'not-a-uuid', 7] as $value) {
            try {
                $strict->toDb($value);
                self::fail('A value that is no UUID was accepted.');
            } catch (ValueNotConvertibleException) {
            }
        }
    }

    // ── DateTimeImmutableConverter ───────────────────────────────────────

    #[Test]
    public function dateTimeConverterRoundTrip(): void
    {
        $c  = new DateTimeImmutableConverter();
        $dt = new \DateTimeImmutable('2026-03-07 12:00:00.000000');
        $db = $c->toDb($dt);
        /** @var \DateTimeImmutable $back */
        $back = $c->toPHP($db);

        self::assertInstanceOf(\DateTimeImmutable::class, $back);
        self::assertSame($dt->format('Y-m-d H:i:s'), $back->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function datesAreWrittenAsUtcWallClockTime(): void
    {
        $saoPaulo = new \DateTimeImmutable('2026-12-06 10:00:00.250000', new \DateTimeZone('America/Sao_Paulo'));

        self::assertSame('2026-12-06 13:00:00.250000', (new DateTimeImmutableConverter())->toDb($saoPaulo));
    }

    /** @return iterable<string, array{string, string}> */
    public static function storedDates(): iterable
    {
        yield 'no offset is UTC'          => ['2026-12-06 13:00:00.250000', '2026-12-06T13:00:00.250000+00:00'];
        yield 'no fraction, no offset'    => ['2026-12-06 13:00:00', '2026-12-06T13:00:00.000000+00:00'];
        yield 'PostgreSQL offset'         => ['2026-12-06 10:00:00.25-03', '2026-12-06T13:00:00.250000+00:00'];
        yield 'ISO 8601 with Z'           => ['2026-12-06T13:00:00Z', '2026-12-06T13:00:00.000000+00:00'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('storedDates')]
    #[Test]
    public function storedDatesAreReadAsUtcInstants(string $stored, string $expected): void
    {
        $read = (new DateTimeImmutableConverter())->toPHP($stored);

        self::assertInstanceOf(\DateTimeImmutable::class, $read);
        self::assertSame($expected, $read->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('UTC', $read->getTimezone()->getName());
    }

    #[Test]
    public function dateTimeConverterNull(): void
    {
        $c = new DateTimeImmutableConverter();
        self::assertNull($c->toPHP(null));
        self::assertNull($c->toDb(null));
    }

    // ── JsonConverter ────────────────────────────────────────────────────

    #[Test]
    public function jsonConverterRoundTrip(): void
    {
        $c    = new JsonConverter();
        $data = ['key' => 'value', 'nested' => ['a', 'b']];
        $json = $c->toDb($data);
        self::assertSame($data, $c->toPHP($json));
    }

    #[Test]
    public function jsonConverterNull(): void
    {
        $c = new JsonConverter();
        self::assertNull($c->toPHP(null));
        self::assertNull($c->toDb(null));
    }

    // ── DecimalConverter ─────────────────────────────────────────────────

    #[Test]
    public function decimalPreservesString(): void
    {
        $c = new DecimalConverter();
        self::assertSame('99.9999999999', $c->toPHP('99.9999999999'));
    }

    /** SQLite gives a float; the cast of PHP writes 14 digits, and an exponent from 1.0E+15 on or below 0.0001. */
    #[Test]
    #[TestWith([1234567890123.45, '1234567890123.45'])]
    #[TestWith([-1234567890123.45, '-1234567890123.45'])]
    #[TestWith([0.00001, '0.00001'])]
    #[TestWith([0.1 + 0.2, '0.3'])]
    #[TestWith([1.0E+18, '1000000000000000000'])]
    #[TestWith([1200.0, '1200'])]
    #[TestWith([-0.0, '0'])]
    public function decimalKeepsTheDigitsOfAFloatWithoutAnExponent(float $stored, string $expected): void
    {
        self::assertSame($expected, (new DecimalConverter())->toPHP($stored));
    }

    // ── EnumConverter ────────────────────────────────────────────────────

    #[Test]
    public function enumConverterByName(): void
    {
        $c = new EnumConverter(TestStatus::class);
        self::assertSame(TestStatus::Active, $c->toPHP('Active'));
        self::assertSame('Active', $c->toDb(TestStatus::Active));
    }

    #[Test]
    public function enumConverterNull(): void
    {
        $c = new EnumConverter(TestStatus::class);
        self::assertNull($c->toPHP(null));
        self::assertNull($c->toDb(null));
    }
}
