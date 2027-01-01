<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration;

use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeConverter\JsonConverter;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Exception\TypeConversionFailedException;
use KaririCode\ORM\Exception\ValueNotConvertibleException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ReadonlyHydratorTest ─────────────────────────────────────────────

final class ReadonlyHydratorTest extends TestCase
{
    private ReadonlyHydrator $hydrator;
    private \KaririCode\ORM\Core\Mapping\ClassMetadata $metadata;

    protected function setUp(): void
    {
        $registry       = new MetadataRegistry(new AttributeReader());
        $this->metadata = $registry->get(OrderFixture::class);
        $this->hydrator = new ReadonlyHydrator(new TypeRegistry());
    }

    #[Test]
    public function hydratesAllColumns(): void
    {
        $row = [
            'id'         => '550e8400-e29b-41d4-a716-446655440000',
            'total'      => '99.99',
            'status'     => 'confirmed',
            'placed_at'  => '2026-03-07 12:00:00.000000',
            'metadata'   => '{"channel":"email"}',
        ];

        /** @var OrderFixture $entity */
        $entity = $this->hydrator->hydrate($this->metadata, $row);

        self::assertInstanceOf(OrderFixture::class, $entity);
        self::assertSame('550e8400-e29b-41d4-a716-446655440000', $entity->id);
        self::assertSame('99.99', $entity->total);
        self::assertSame('confirmed', $entity->status);
        self::assertSame('2026-03-07 12:00:00', $entity->placedAt->format('Y-m-d H:i:s'));
        self::assertSame(['channel' => 'email'], $entity->metadata);
    }

    #[Test]
    public function extractRoundTrip(): void
    {
        $row = [
            'id'        => 'abc-123',
            'total'     => '10.00',
            'status'    => 'pending',
            'placed_at' => '2026-01-01 00:00:00.000000',
            'metadata'  => '{"channel":"email"}',
        ];

        $entity    = $this->hydrator->hydrate($this->metadata, $row);
        $extracted = $this->hydrator->extract($this->metadata, $entity);

        self::assertSame($row, $extracted);
    }

    #[Test]
    public function hydrateIgnoresMissingColumns(): void
    {
        // 'metadata' is absent from the row: hydration must skip it, not fail
        $row = [
            'id'        => 'xyz',
            'total'     => '0.00',
            'status'    => 'draft',
            'placed_at' => '2026-03-07 00:00:00.000000',
        ];

        $entity = $this->hydrator->hydrate($this->metadata, $row);

        self::assertInstanceOf(OrderFixture::class, $entity);
        self::assertSame('draft', $entity->status);
        self::assertFalse((new \ReflectionProperty(OrderFixture::class, 'metadata'))->isInitialized($entity));
    }

    #[Test]
    public function hydrateRejectsNullForNonNullableProperty(): void
    {
        // JSON null into a non-nullable array is a mapping error — reported as a
        // type conversion failure naming the property, not as "not writable"
        $row = [
            'id'        => 'xyz',
            'total'     => '0.00',
            'status'    => 'draft',
            'placed_at' => '2026-03-07 00:00:00.000000',
            'metadata'  => 'null',
        ];

        $this->expectException(\KaririCode\ORM\Exception\HydrationException::class);
        $this->expectExceptionMessage('OrderFixture::$metadata');

        $this->hydrator->hydrate($this->metadata, $row);
    }

    /** PHP's JsonException named neither the entity nor the property. */
    #[Test]
    #[Group('fail-closed')]
    public function aColumnWithMalformedJsonIsReportedWithItsProperty(): void
    {
        $row = ['id' => 'x', 'total' => '0.00', 'status' => 'draft', 'placed_at' => '2026-01-01 00:00:00', 'metadata' => '{"channel":'];

        try {
            $this->hydrator->hydrate($this->metadata, $row);
            self::fail('The malformed JSON was read.');
        } catch (TypeConversionFailedException $failure) {
            self::assertSame([OrderFixture::class, 'metadata', 'string'], [$failure->class, $failure->property, $failure->valueType]);
            self::assertStringNotContainsString('channel', $failure->getMessage());
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function aValueThatJsonCannotHoldIsReportedByItsConverter(): void
    {
        foreach ([["caf\xE9"], [INF]] as $value) {
            try {
                (new JsonConverter())->toDb($value);
                self::fail('The value was written.');
            } catch (ValueNotConvertibleException $failure) {
                self::assertSame('json', $failure->type);
            }
        }
    }
}
