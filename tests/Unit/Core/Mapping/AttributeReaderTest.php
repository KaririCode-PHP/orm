<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping;

use KaririCode\ORM\Exception\UnknownIndexColumnException;
use KaririCode\ORM\Exception\UnknownIdStrategyException;
use KaririCode\ORM\Exception\MissingEntityAttributeException;
use KaririCode\ORM\Exception\MissingIdPropertyException;
use KaririCode\ORM\Exception\AmbiguousIdException;
use KaririCode\ORM\Exception\UnsafeConstructorMappingException;
use KaririCode\ORM\Exception\InvalidRelationOptionException;
use KaririCode\ORM\Exception\InvalidAllocationSizeException;
use KaririCode\ORM\Exception\CacheableTenantScopedException;
use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Mapping\IndexMetadata;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Tests\Integration\Sequence\Fixture\InvoiceFixture;
use KaririCode\ORM\Tests\Integration\Sequence\Fixture\PooledInvoiceFixture;
use KaririCode\ORM\Tests\Integration\Core\Schema\Fixture\WarehouseFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\BadIndexFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\BadRelationFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\CacheableTenantFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\ConstructedByOthersFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\ConstructedIdentityFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\ConstructedMutableFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\ConstructedPartlyFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\LedgerFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\MorphWithoutTypeFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\NoIdFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\SharedSequenceFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\TwoIdsFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\UnknownIdStrategyFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\ZeroAllocationFixture;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use KaririCode\ORM\Core\Relation\RelationLoadMode;

// ── AttributeReaderTest ──────────────────────────────────────────────

final class AttributeReaderTest extends TestCase
{
    private AttributeReader $reader;

    protected function setUp(): void
    {
        $this->reader = new AttributeReader();
    }

    #[Test]
    public function readsEntityMetadata(): void
    {
        $meta = $this->reader->read(NotificationFixture::class);

        self::assertSame('notifications', $meta->table);
        self::assertSame('notify', $meta->schema);
        self::assertTrue($meta->rlsEnabled);
        self::assertFalse($meta->readOnly);
    }

    #[Test]
    public function qualifiedTableIncludesSchema(): void
    {
        $meta = $this->reader->read(NotificationFixture::class);
        self::assertSame('notify.notifications', $meta->qualifiedTable());
    }

    #[Test]
    public function qualifiedTablePublicSchemaOmitted(): void
    {
        $meta = $this->reader->read(AttachmentFixture::class);
        self::assertSame('attachments', $meta->qualifiedTable());
    }

    #[Test]
    public function readsIdColumn(): void
    {
        $meta = $this->reader->read(NotificationFixture::class);

        self::assertSame('id', $meta->idColumn->propertyName);
        self::assertSame('id', $meta->idColumn->columnName);
        self::assertSame('uuid', $meta->idColumn->type);
        self::assertTrue($meta->idColumn->isId);
        self::assertSame('assigned', $meta->idColumn->idStrategy);
    }

    #[Test]
    public function readsIdentityStrategy(): void
    {
        $meta = $this->reader->read(AttachmentFixture::class);
        self::assertSame('identity', $meta->idColumn->idStrategy);
        self::assertTrue($meta->idColumn->generated);
    }

    #[Test]
    public function readsSequenceStrategy(): void
    {
        $meta = $this->reader->read(LedgerFixture::class);

        self::assertSame('sequence', $meta->idColumn->idStrategy);
        self::assertFalse($meta->idColumn->generated);
        self::assertSame(1, $meta->idColumn->allocationSize);
        self::assertSame(['id', 'name'], array_map(static fn(ColumnMetadata $c): string => $c->columnName, $meta->insertableColumns()), 'the INSERT writes the id persist() took');
        self::assertSame('billing.ledgers_id_seq', $meta->idSequence());
    }

    #[Test]
    public function anExplicitSequenceNameIsKept(): void
    {
        $shared = $this->reader->read(SharedSequenceFixture::class);
        self::assertSame('shared.ids', $shared->idSequence(), 'a qualified name keeps its schema');
        self::assertSame(5, $shared->idColumn->allocationSize);

        self::assertSame('pooled_invoices_seq', $this->reader->read(PooledInvoiceFixture::class)->idSequence());
        self::assertSame('invoices_id_seq', $this->reader->read(InvoiceFixture::class)->idSequence());
    }

    #[Test]
    public function anUnknownIdStrategyIsRefused(): void
    {
        $this->expectException(UnknownIdStrategyException::class);
        $this->expectExceptionCode(5341);

        $this->reader->read(UnknownIdStrategyFixture::class);
    }

    #[Test]
    public function anAllocationSizeBelowOneIsRefused(): void
    {
        $this->expectException(InvalidAllocationSizeException::class);
        $this->expectExceptionCode(5343);

        $this->reader->read(ZeroAllocationFixture::class);
    }

    /** @param class-string $class */
    #[Test]
    #[TestWith([NoIdFixture::class, MissingIdPropertyException::class])]
    #[TestWith([TwoIdsFixture::class, AmbiguousIdException::class])]
    #[TestWith([MorphWithoutTypeFixture::class, InvalidRelationOptionException::class])]
    #[TestWith([ConstructedMutableFixture::class, UnsafeConstructorMappingException::class])]
    #[TestWith([ConstructedIdentityFixture::class, UnsafeConstructorMappingException::class])]
    #[TestWith([ConstructedPartlyFixture::class, UnsafeConstructorMappingException::class])]
    #[TestWith([ConstructedByOthersFixture::class, UnsafeConstructorMappingException::class])]
    public function aMappingThatCannotWorkIsRefusedWhenItIsRead(string $class, string $refusal): void
    {
        self::assertTrue(is_a($refusal, \Throwable::class, allow_string: true));
        $this->expectException($refusal);

        $this->reader->read($class);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aTenantScopedEntityCannotBeCacheable(): void
    {
        $this->expectException(CacheableTenantScopedException::class);
        $this->expectExceptionCode(5344);

        $this->reader->read(CacheableTenantFixture::class);
    }

    #[Test]
    public function readsIndexesAndEmbeddedColumns(): void
    {
        $meta = $this->reader->read(WarehouseFixture::class);

        self::assertEquals([
            new IndexMetadata(name: 'warehouses_city_idx', columns: ['city'], unique: false, type: 'btree'),
            new IndexMetadata(name: 'warehouses_code_city', columns: ['code', 'city'], unique: true, type: 'btree'),
        ], $meta->indexes);
        self::assertSame(
            [['address_street', 'string', true], ['address_zip', 'string', true]],
            array_map(static fn(ColumnMetadata $c): array => [$c->columnName, $c->type, $c->nullable], $meta->embeddedColumns),
            'a nullable embedded object makes every column nullable',
        );
    }

    #[Test]
    public function anIndexOnAnUnmappedColumnIsRefused(): void
    {
        $this->expectException(UnknownIndexColumnException::class);
        $this->expectExceptionCode(5345);

        $this->reader->read(BadIndexFixture::class);
    }

    #[Test]
    public function aDefaultIndexNameFitsPostgreSqlsLimit(): void
    {
        self::assertSame('orders_tenant_id_created_at_idx', IndexMetadata::named(table: 'orders', columns: ['tenant_id', 'created_at'], unique: false));
        self::assertSame('orders_sku_uniq', IndexMetadata::named(table: 'orders', columns: ['sku'], unique: true));

        $long = IndexMetadata::named(table: 'an_unusually_long_table_name', columns: ['first_long_column', 'second_long_column'], unique: false);
        self::assertSame(63, strlen($long));
        self::assertSame($long, IndexMetadata::named(table: 'an_unusually_long_table_name', columns: ['first_long_column', 'second_long_column'], unique: false), 'the same every time');
        self::assertMatchesRegularExpression('/^an_unusually_long_table_name_first_long_column_second__[0-9a-f]{8}$/', $long, 'cut to 54, then a hash');
    }

    #[Test]
    public function anUnknownFetchModeIsRefused(): void
    {
        $this->expectException(InvalidRelationOptionException::class);
        $this->expectExceptionCode(5346);

        $this->reader->read(BadRelationFixture::class);
    }

    #[Test]
    public function readsColumns(): void
    {
        $meta  = $this->reader->read(NotificationFixture::class);
        $names = array_map(fn($c) => $c->columnName, $meta->columns);

        self::assertContains('tenant_id', $names);
        self::assertContains('status', $names);
        self::assertContains('created_at', $names);
    }

    #[Test]
    public function insertableButNotUpdatable(): void
    {
        $meta = $this->reader->read(NotificationFixture::class);
        $col  = $meta->columnForProperty('createdAt');

        self::assertNotNull($col);
        self::assertTrue($col->insertable);
        self::assertFalse($col->updatable);
    }

    #[Test]
    public function readsRelation(): void
    {
        $meta = $this->reader->read(NotificationFixture::class);

        self::assertCount(1, $meta->relations);
        self::assertSame('attachments', $meta->relations[0]->propertyName);
        self::assertSame(Relation::HAS_MANY, $meta->relations[0]->type);
        self::assertSame(AttachmentFixture::class, $meta->relations[0]->targetEntity);
        self::assertSame(RelationLoadMode::LAZY, $meta->relations[0]->fetch);
    }

    #[Test]
    public function readsLifecycleCallbacks(): void
    {
        $meta = $this->reader->read(NotificationFixture::class);
        self::assertContains('onPrePersist', $meta->callbacksFor('prePersist'));
    }

    #[Test]
    public function throwsOnMissingEntityAttribute(): void
    {
        $this->expectException(MissingEntityAttributeException::class);
        $this->expectExceptionCode(5201);

        $this->reader->read(NoEntityAttributeFixture::class);
    }

    #[Test]
    public function metadataRegistryCachesResult(): void
    {
        $registry = new MetadataRegistry($this->reader);

        $first  = $registry->get(NotificationFixture::class);
        $second = $registry->get(NotificationFixture::class);

        self::assertSame($first, $second);
    }

    #[Test]
    public function warmUp(): void
    {
        $registry = new MetadataRegistry($this->reader);
        $registry->warmUp([NotificationFixture::class, AttachmentFixture::class]);

        self::assertTrue($registry->has(NotificationFixture::class));
        self::assertTrue($registry->has(AttachmentFixture::class));
    }

    #[Test]
    public function entityAttributeOnAClassThatIsNoEntityIsRefused(): void
    {
        $this->expectException(\KaririCode\ORM\Exception\MappingException::class);
        $this->expectExceptionCode(5210);
        (new AttributeReader())->read(NotAnEntityFixture::class);
    }
}
