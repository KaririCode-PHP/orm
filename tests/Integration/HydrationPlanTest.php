<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration;

use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeConverter\TypeConverter;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Tests\Integration\Regression\MemberFixture;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HydrationPlanTest extends TestCase
{
    #[Test]
    public function registryMissesResolveEnumsOnlyAndRejectUnknownTypes(): void
    {
        $metadata = (new AttributeReader())->read(ConverterFixture::class);
        $hydrator = new ReadonlyHydrator(new TypeRegistry());
        $entry = $hydrator->hydrate($metadata, ['mode' => 'eager']);
        self::assertInstanceOf(ConverterFixture::class, $entry);
        self::assertSame(\KaririCode\ORM\Core\Relation\RelationLoadMode::EAGER, $entry->mode);

        $fresh = new ReadonlyHydrator(new TypeRegistry());
        self::assertSame('eager', $fresh->extract($metadata, $entry)['mode']);
        $this->expectException(\KaririCode\ORM\Exception\TypeConversionFailedException::class);
        $hydrator->hydrate($metadata, ['other' => 'refuse']);
    }

    #[Test]
    public function partialAndFullRowsShareDescriptorsWithoutRetainingEntitiesOrMetadata(): void
    {
        $hydrator = new ReadonlyHydrator(new TypeRegistry());
        $metadata = (new AttributeReader())->read(MemberFixture::class);
        $partial = $hydrator->hydrate($metadata, ['id' => 'one']);
        self::assertSame(['id' => 'one', 'email' => null, 'email_upper' => null], $hydrator->extract($metadata, $partial));
        $entity = $hydrator->hydrate($metadata, ['id' => 'two', 'email' => 'raw', 'email_upper' => 'unused']);
        self::assertInstanceOf(MemberFixture::class, $entity);
        self::assertSame('RAW', $entity->emailUpper);
        self::assertSame(['id' => 'two', 'email' => 'raw', 'email_upper' => null], $hydrator->extract($metadata, $entity));

        $rowRef = \WeakReference::create($entity);
        $keyRef = \WeakReference::create($metadata);
        unset($entity, $partial, $metadata);
        self::assertNull($rowRef->get());
        self::assertNull($keyRef->get());
    }

    #[Test]
    public function replacingAConverterAffectsBothDirectionsOfAWarmPlan(): void
    {
        $types = new TypeRegistry();
        $hydrator = new ReadonlyHydrator($types);
        $metadata = (new AttributeReader())->read(OrderFixture::class);
        $first = $hydrator->hydrate($metadata, ['status' => 'one']);
        $types->register('string', new class implements TypeConverter {
            public function toPHP(mixed $value): ?string
            {
                return is_string($value) ? strtoupper($value) : null;
            }

            public function toDb(mixed $value): ?string
            {
                return is_string($value) ? 'db-' . $value : null;
            }
        });
        self::assertSame('db-one', $hydrator->extract($metadata, $first)['status']);
        $second = $hydrator->hydrate($metadata, ['status' => 'two']);
        self::assertInstanceOf(OrderFixture::class, $second);
        self::assertSame('TWO', $second->status);
    }

    #[Test]
    public function aPartialRowDefersAnUnmappedPropertyUntilRequested(): void
    {
        $hydrator = new ReadonlyHydrator(new TypeRegistry());
        $original = (new AttributeReader())->read(OrderFixture::class);
        $metadata = new ClassMetadata(
            class: OrderFixture::class,
            table: 'orders',
            schema: 'public',
            rlsEnabled: false,
            readOnly: false,
            idColumn: $original->idColumn,
            columns: [new ColumnMetadata('missing', 'other', 'string', true, true, true, false)],
            relations: [],
            embedded: [],
            lifecycleCallbacks: [],
        );
        $entity = $hydrator->hydrate($metadata, ['id' => 'partial']);
        self::assertInstanceOf(OrderFixture::class, $entity);
        self::assertSame('partial', $entity->id);
        $this->expectException(\ReflectionException::class);
        $hydrator->hydrate($metadata, ['id' => 'full', 'other' => 'refuse']);
    }
}
