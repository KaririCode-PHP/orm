<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Hydration;

use KaririCode\ORM\Exception\HydrationException;
use KaririCode\ORM\Hydration\TypeConverter\DateTimeImmutableConverter;
use KaririCode\ORM\Hydration\TypeConverter\DecimalConverter;
use KaririCode\ORM\Hydration\TypeConverter\EnumConverter;
use KaririCode\ORM\Hydration\TypeConverter\FloatConverter;
use KaririCode\ORM\Hydration\TypeConverter\IntConverter;
use KaririCode\ORM\Hydration\TypeConverter\JsonConverter;
use KaririCode\ORM\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Hydration\TypeConverter\StringConverter;
use KaririCode\ORM\Hydration\TypeConverter\TypeConverter;
use KaririCode\ORM\Hydration\TypeConverter\UuidConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// ── ScalarGuardTest ──────────────────────────────────────────────────

enum GuardStatus: string
{
    case Open = 'open';
}

enum GuardLevel: int
{
    case Low = 1;
}

enum GuardFlag
{
    case On;
}

/** Converters refuse arrays and objects with HydrationException 5215 instead of casting them. */
final class ScalarGuardTest extends TestCase
{
    public function testScalarsPassUnchanged(): void
    {
        self::assertSame(7, ScalarValue::scalar(7, 'int'));
        self::assertSame('7', ScalarValue::scalar('7', 'int'));
        self::assertSame(1.5, ScalarValue::scalar(1.5, 'float'));
        self::assertTrue(ScalarValue::scalar(true, 'bool'));
    }

    public function testStringAcceptsStringable(): void
    {
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return 'ok';
            }
        };

        self::assertSame('ok', ScalarValue::string($stringable, 'string'));
        self::assertSame('12', ScalarValue::string(12, 'string'));
    }

    public function testScalarRefusesStringable(): void
    {
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return 'ok';
            }
        };

        $this->expectException(HydrationException::class);
        $this->expectExceptionCode(5215);
        ScalarValue::scalar($stringable, 'int');
    }

    /** @return iterable<string, array{TypeConverter, bool}> converter, whether toDb is guarded too */
    public static function guardedConverters(): iterable
    {
        yield 'int' => [new IntConverter(), true];
        yield 'float' => [new FloatConverter(), true];
        yield 'string' => [new StringConverter(), true];
        yield 'uuid' => [new UuidConverter(), true];
        yield 'decimal' => [new DecimalConverter(), true];
        yield 'json' => [new JsonConverter(), false];
        yield 'datetime' => [new DateTimeImmutableConverter(), true];
    }

    #[DataProvider('guardedConverters')]
    public function testArraysAreRefusedOnTheWayIn(TypeConverter $converter, bool $guardedOut): void
    {
        try {
            $converter->toPHP(['not', 'a', 'scalar']);
            self::fail('an array was converted');
        } catch (HydrationException $e) {
            self::assertSame(5215, $e->getCode());
            self::assertStringNotContainsString('scalar', $e->getMessage(), 'the value is not echoed');
        }

        if ($guardedOut) {
            $this->expectException(HydrationException::class);
            $this->expectExceptionCode(5215);
            $converter->toDb(new \stdClass());
        }
    }

    public function testConvertersStillCastScalars(): void
    {
        self::assertSame(42, (new IntConverter())->toPHP('42'));
        self::assertSame(42, (new IntConverter())->toDb(42.0));
        self::assertSame(2.5, (new FloatConverter())->toPHP('2.5'));
        self::assertSame('10.00', (new DecimalConverter())->toDb('10.00'));
        self::assertSame('a', (new StringConverter())->toPHP('a'));
        self::assertSame('u-1', (new UuidConverter())->toDb('u-1'));
        self::assertNull((new IntConverter())->toPHP(null));
    }

    public function testMalformedDateIsRefused(): void
    {
        $this->expectException(HydrationException::class);
        $this->expectExceptionCode(5215);
        (new DateTimeImmutableConverter())->toPHP('not a date at all');
    }

    public function testDatesInBothFormatsAreRead(): void
    {
        $converter = new DateTimeImmutableConverter();

        self::assertSame('2026-03-07 12:00:00.250000', $converter->toPHP('2026-03-07 12:00:00.250000')?->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-03-07 12:00:00.000000', $converter->toPHP('2026-03-07 12:00:00')?->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-03-07 12:00:00.000000', $converter->toDb(new \DateTimeImmutable('2026-03-07 12:00:00')));
        self::assertSame('2026-03-07', $converter->toDb('2026-03-07'));
    }

    public function testBackedEnumUnknownValueIsCodedNotAValueError(): void
    {
        $this->expectException(HydrationException::class);
        $this->expectExceptionCode(5214);
        (new EnumConverter(GuardStatus::class))->toPHP('closed');
    }

    public function testBackedEnumRefusesValuesOfTheWrongKind(): void
    {
        $this->expectException(HydrationException::class);
        $this->expectExceptionCode(5214);
        (new EnumConverter(GuardLevel::class))->toPHP(['1']);
    }

    public function testEnumsConvertBothWays(): void
    {
        self::assertSame(GuardStatus::Open, (new EnumConverter(GuardStatus::class))->toPHP('open'));
        self::assertSame(GuardStatus::Open, (new EnumConverter(GuardStatus::class))->toPHP('Open'));
        self::assertSame(GuardLevel::Low, (new EnumConverter(GuardLevel::class))->toPHP(1));
        self::assertSame(GuardFlag::On, (new EnumConverter(GuardFlag::class))->toPHP('On'));
        self::assertSame('open', (new EnumConverter(GuardStatus::class))->toDb(GuardStatus::Open));
        self::assertSame('1', (new EnumConverter(GuardLevel::class))->toDb(GuardLevel::Low));
        self::assertSame('On', (new EnumConverter(GuardFlag::class))->toDb(GuardFlag::On));
        self::assertNull((new EnumConverter(GuardFlag::class))->toDb(null));
    }

    public function testPureEnumWithAnUnknownNameIsRefused(): void
    {
        $this->expectException(HydrationException::class);
        $this->expectExceptionCode(5214);
        (new EnumConverter(GuardFlag::class))->toPHP('Off');
    }

    public function testEnumToDbRefusesAValueThatIsNoEnum(): void
    {
        $this->expectException(HydrationException::class);
        $this->expectExceptionCode(5214);
        (new EnumConverter(GuardFlag::class))->toDb('On');
    }
}
