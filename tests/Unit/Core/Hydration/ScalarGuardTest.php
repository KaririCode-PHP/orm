<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Hydration;

use KaririCode\ORM\Exception\ValueNotConvertibleException;
use KaririCode\ORM\Exception\UnknownEnumCaseException;
use KaririCode\ORM\Exception\HydrationException;
use KaririCode\ORM\Core\Hydration\TypeConverter\DateTimeImmutableConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\DecimalConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\EnumConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\FloatConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\IntConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\JsonConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Core\Hydration\TypeConverter\StringConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\TypeConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\UuidConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ScalarGuardTest ──────────────────────────────────────────────────

/** Converters refuse arrays and objects with ValueNotConvertibleException instead of casting them. */
final class ScalarGuardTest extends TestCase
{
    #[Test]
    public function scalarsPassUnchanged(): void
    {
        self::assertSame(7, ScalarValue::scalar(7, 'int'));
        self::assertSame('7', ScalarValue::scalar('7', 'int'));
        self::assertSame(1.5, ScalarValue::scalar(1.5, 'float'));
        self::assertTrue(ScalarValue::scalar(true, 'bool'));
    }

    #[Test]
    public function stringAcceptsStringable(): void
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

    #[Test]
    #[Group('fail-closed')]
    public function scalarRefusesStringable(): void
    {
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return 'ok';
            }
        };

        $this->expectException(ValueNotConvertibleException::class);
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
    #[Test]
    #[Group('fail-closed')]
    public function arraysAreRefusedOnTheWayIn(TypeConverter $converter, bool $guardedOut): void
    {
        try {
            $converter->toPHP(['not', 'a', 'scalar']);
            self::fail('an array was converted');
        } catch (HydrationException $e) {
            self::assertSame(5215, $e->getCode());
            self::assertStringNotContainsString('scalar', $e->getMessage(), 'the value is not echoed');
        }

        if ($guardedOut) {
            $this->expectException(ValueNotConvertibleException::class);
            $this->expectExceptionCode(5215);
            $converter->toDb(new \stdClass());
        }
    }

    #[Test]
    public function convertersStillCastScalars(): void
    {
        self::assertSame(42, (new IntConverter())->toPHP('42'));
        self::assertSame(42, (new IntConverter())->toDb(42.0));
        self::assertSame(2.5, (new FloatConverter())->toPHP('2.5'));
        self::assertSame('10.00', (new DecimalConverter())->toDb('10.00'));
        self::assertSame('a', (new StringConverter())->toPHP('a'));
        self::assertSame('u-1', (new UuidConverter())->toDb('u-1'));
        self::assertNull((new IntConverter())->toPHP(null));
    }

    #[Test]
    #[Group('fail-closed')]
    public function malformedDateIsRefused(): void
    {
        $this->expectException(ValueNotConvertibleException::class);
        $this->expectExceptionCode(5215);
        (new DateTimeImmutableConverter())->toPHP('not a date at all');
    }

    #[Test]
    public function datesInBothFormatsAreRead(): void
    {
        $converter = new DateTimeImmutableConverter();

        self::assertSame('2026-03-07 12:00:00.250000', $converter->toPHP('2026-03-07 12:00:00.250000')?->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-03-07 12:00:00.000000', $converter->toPHP('2026-03-07 12:00:00')?->format('Y-m-d H:i:s.u'));
        self::assertSame('2026-03-07 12:00:00.000000', $converter->toDb(new \DateTimeImmutable('2026-03-07 12:00:00')));
        self::assertSame('2026-03-07', $converter->toDb('2026-03-07'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function backedEnumUnknownValueIsCodedNotAValueError(): void
    {
        $this->expectException(UnknownEnumCaseException::class);
        $this->expectExceptionCode(5214);
        (new EnumConverter(GuardStatus::class))->toPHP('closed');
    }

    #[Test]
    #[Group('fail-closed')]
    public function backedEnumRefusesValuesOfTheWrongKind(): void
    {
        $this->expectException(UnknownEnumCaseException::class);
        $this->expectExceptionCode(5214);
        (new EnumConverter(GuardLevel::class))->toPHP(['1']);
    }

    #[Test]
    public function enumsConvertBothWays(): void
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

    #[Test]
    public function pureEnumWithAnUnknownNameIsRefused(): void
    {
        $this->expectException(UnknownEnumCaseException::class);
        $this->expectExceptionCode(5214);
        (new EnumConverter(GuardFlag::class))->toPHP('Off');
    }

    #[Test]
    public function enumToDbRefusesAValueThatIsNoEnum(): void
    {
        $this->expectException(UnknownEnumCaseException::class);
        $this->expectExceptionCode(5214);
        (new EnumConverter(GuardFlag::class))->toDb('On');
    }
}
