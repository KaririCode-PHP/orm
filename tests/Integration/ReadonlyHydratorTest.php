<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration;

use KaririCode\ORM\Attribute\Column;
use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Contract\Entity as EntityContract;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Hydration\TypeRegistry;
use KaririCode\ORM\Mapping\AttributeReader;
use KaririCode\ORM\Mapping\MetadataRegistry;
use PHPUnit\Framework\TestCase;

// ── Fixture ──────────────────────────────────────────────────────────

#[Entity(table: 'orders')]
final class OrderFixture implements EntityContract
{
    #[Id]
    #[Column(name: 'id', type: 'uuid')]
    public readonly string $id;

    #[Column(name: 'total', type: 'decimal')]
    public readonly string $total;

    #[Column(name: 'status', type: 'string')]
    public readonly string $status;

    #[Column(name: 'placed_at', type: 'datetime_immutable')]
    public readonly \DateTimeImmutable $placedAt;

    /** @var array<string, mixed> */
    #[Column(name: 'metadata', type: 'json')]
    public readonly array $metadata;
}

// ── ReadonlyHydratorTest ─────────────────────────────────────────────

final class ReadonlyHydratorTest extends TestCase
{
    private ReadonlyHydrator $hydrator;
    private \KaririCode\ORM\Mapping\ClassMetadata $metadata;

    protected function setUp(): void
    {
        $registry       = new MetadataRegistry(new AttributeReader());
        $this->metadata = $registry->get(OrderFixture::class);
        $this->hydrator = new ReadonlyHydrator(new TypeRegistry());
    }

    public function testHydratesAllColumns(): void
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

    public function testExtractRoundTrip(): void
    {
        $row = [
            'id'        => 'abc-123',
            'total'     => '10.00',
            'status'    => 'pending',
            'placed_at' => '2026-01-01 00:00:00.000000',
            'metadata'  => '{}',
        ];

        $entity    = $this->hydrator->hydrate($this->metadata, $row);
        $extracted = $this->hydrator->extract($this->metadata, $entity);

        self::assertSame('abc-123', $extracted['id']);
        self::assertSame('10.00', $extracted['total']);
        self::assertSame('pending', $extracted['status']);
    }

    public function testHydrateIgnoresMissingColumns(): void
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

    public function testHydrateRejectsNullForNonNullableProperty(): void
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
}
