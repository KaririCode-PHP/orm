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
use PHPUnit\Framework\TestCase;

// ── TypeConverterTest ────────────────────────────────────────────────

final class TypeConverterTest extends TestCase
{
    // ── StringConverter ──────────────────────────────────────────────────

    public function testStringConverterNullable(): void
    {
        $c = new StringConverter();
        self::assertNull($c->toPHP(null));
        self::assertNull($c->toDb(null));
    }

    public function testStringConverterCasts(): void
    {
        $c = new StringConverter();
        self::assertSame('42', $c->toPHP(42));
        // PHP canonical cast — the same value PDO binds for a bool in a string column
        self::assertSame('1', $c->toDb(true));
        self::assertNull($c->toDb(null));
    }

    // ── BoolConverter ────────────────────────────────────────────────────

    public function testBoolConverterPostgresFormat(): void
    {
        $c = new BoolConverter();
        self::assertTrue($c->toPHP('t'));
        self::assertFalse($c->toPHP('f'));
        self::assertNull($c->toPHP(null));
    }

    // ── IntConverter ─────────────────────────────────────────────────────

    public function testIntConverterCasts(): void
    {
        $c = new IntConverter();
        self::assertSame(42, $c->toPHP('42'));
        self::assertSame(42, $c->toDb('42'));
        self::assertNull($c->toPHP(null));
    }

    // ── UuidConverter ────────────────────────────────────────────────────

    public function testUuidPassthrough(): void
    {
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $c    = new UuidConverter();
        self::assertSame($uuid, $c->toPHP($uuid));
        self::assertSame($uuid, $c->toDb($uuid));
    }

    // ── DateTimeImmutableConverter ───────────────────────────────────────

    public function testDateTimeConverterRoundTrip(): void
    {
        $c  = new DateTimeImmutableConverter();
        $dt = new \DateTimeImmutable('2026-03-07 12:00:00.000000');
        $db = $c->toDb($dt);
        /** @var \DateTimeImmutable $back */
        $back = $c->toPHP($db);

        self::assertInstanceOf(\DateTimeImmutable::class, $back);
        self::assertSame($dt->format('Y-m-d H:i:s'), $back->format('Y-m-d H:i:s'));
    }

    public function testDatesAreWrittenAsUtcWallClockTime(): void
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
    public function testStoredDatesAreReadAsUtcInstants(string $stored, string $expected): void
    {
        $read = (new DateTimeImmutableConverter())->toPHP($stored);

        self::assertInstanceOf(\DateTimeImmutable::class, $read);
        self::assertSame($expected, $read->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('UTC', $read->getTimezone()->getName());
    }

    public function testDateTimeConverterNull(): void
    {
        $c = new DateTimeImmutableConverter();
        self::assertNull($c->toPHP(null));
        self::assertNull($c->toDb(null));
    }

    // ── JsonConverter ────────────────────────────────────────────────────

    public function testJsonConverterRoundTrip(): void
    {
        $c    = new JsonConverter();
        $data = ['key' => 'value', 'nested' => ['a', 'b']];
        $json = $c->toDb($data);
        self::assertSame($data, $c->toPHP($json));
    }

    public function testJsonConverterNull(): void
    {
        $c = new JsonConverter();
        self::assertNull($c->toPHP(null));
        self::assertNull($c->toDb(null));
    }

    // ── DecimalConverter ─────────────────────────────────────────────────

    public function testDecimalPreservesString(): void
    {
        $c = new DecimalConverter();
        self::assertSame('99.9999999999', $c->toPHP('99.9999999999'));
    }

    // ── EnumConverter ────────────────────────────────────────────────────

    public function testEnumConverterByName(): void
    {
        $c = new EnumConverter(TestStatus::class);
        self::assertSame(TestStatus::Active, $c->toPHP('Active'));
        self::assertSame('Active', $c->toDb(TestStatus::Active));
    }

    public function testEnumConverterNull(): void
    {
        $c = new EnumConverter(TestStatus::class);
        self::assertNull($c->toPHP(null));
        self::assertNull($c->toDb(null));
    }
}
