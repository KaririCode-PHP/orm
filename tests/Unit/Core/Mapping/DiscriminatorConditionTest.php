<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping;

use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\DiscriminatorMetadata;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\CardPaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\CustomerFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\DraftPaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\InstantPixPaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\PaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\PixPaymentFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── DiscriminatorConditionTest ───────────────────────────────────────

/**
 * The condition each class of a single-table hierarchy selects with, and
 * whether a ghost can stand for its rows (ClassMetadata::isLeaf()).
 */
final class DiscriminatorConditionTest extends TestCase
{
    /** @return iterable<string, array{class-string, string|null, list<string>, bool}> */
    public static function classes(): iterable
    {
        yield 'the root: every value of the map' => [PaymentFixture::class, 'kind IN (:__disc_0, :__disc_1, :__disc_2)', ['card', 'pix', 'pix_instant'], false];
        yield 'a class and its subclass'         => [PixPaymentFixture::class, 'kind IN (:__disc_0, :__disc_1)', ['pix', 'pix_instant'], false];
        yield 'a leaf'                           => [CardPaymentFixture::class, 'kind IN (:__disc_0)', ['card'], true];
        yield 'a leaf below a leaf'              => [InstantPixPaymentFixture::class, 'kind IN (:__disc_0)', ['pix_instant'], true];
        yield 'an abstract class with no rows'   => [DraftPaymentFixture::class, '1 = 0', [], false];
        yield 'outside a hierarchy'              => [CustomerFixture::class, null, [], true];
    }

    /**
     * @param class-string  $class
     * @param list<string>  $values
     */
    #[DataProvider('classes')]
    #[Test]
    public function theConditionAndTheLeafOfEachClass(string $class, ?string $sql, array $values, bool $leaf): void
    {
        $meta      = (new AttributeReader())->read($class);
        $condition = $meta->discriminatorCondition();

        self::assertSame($sql, $condition?->sql);
        self::assertSame($values, array_values($condition->bindings ?? []));
        self::assertSame($leaf, $meta->isLeaf());
    }

    #[Test]
    public function thePrefixQualifiesTheColumn(): void
    {
        self::assertSame('t.kind IN (:__disc_0)', (new AttributeReader())->read(CardPaymentFixture::class)->discriminatorCondition('t.')?->sql);
    }

    #[Test]
    public function numericValuesStayStrings(): void
    {
        $discriminator = new DiscriminatorMetadata(column: 'kind', map: ['1' => CardPaymentFixture::class, '2' => PixPaymentFixture::class], rootClass: PaymentFixture::class);

        self::assertSame(['1', '2'], $discriminator->valuesFor(PaymentFixture::class));
        self::assertSame('2', $discriminator->resolveValue(PixPaymentFixture::class));
        self::assertNull($discriminator->resolveValue(InstantPixPaymentFixture::class));
        self::assertSame(CardPaymentFixture::class, $discriminator->resolveClass('1'));
    }
}
