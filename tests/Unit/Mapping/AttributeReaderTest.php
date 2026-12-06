<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Mapping;

use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Exception\MappingException;
use KaririCode\ORM\Mapping\AttributeReader;
use KaririCode\ORM\Mapping\MetadataRegistry;
use PHPUnit\Framework\TestCase;

// ── AttributeReaderTest ──────────────────────────────────────────────

final class AttributeReaderTest extends TestCase
{
    private AttributeReader $reader;

    protected function setUp(): void
    {
        $this->reader = new AttributeReader();
    }

    public function testReadsEntityMetadata(): void
    {
        $meta = $this->reader->read(NotificationFixture::class);

        self::assertSame('notifications', $meta->table);
        self::assertSame('notify', $meta->schema);
        self::assertTrue($meta->rlsEnabled);
        self::assertFalse($meta->readOnly);
    }

    public function testQualifiedTableIncludesSchema(): void
    {
        $meta = $this->reader->read(NotificationFixture::class);
        self::assertSame('notify.notifications', $meta->qualifiedTable());
    }

    public function testQualifiedTablePublicSchemaOmitted(): void
    {
        $meta = $this->reader->read(AttachmentFixture::class);
        self::assertSame('attachments', $meta->qualifiedTable());
    }

    public function testReadsIdColumn(): void
    {
        $meta = $this->reader->read(NotificationFixture::class);

        self::assertSame('id', $meta->idColumn->propertyName);
        self::assertSame('id', $meta->idColumn->columnName);
        self::assertSame('uuid', $meta->idColumn->type);
        self::assertTrue($meta->idColumn->isId);
        self::assertSame('assigned', $meta->idColumn->idStrategy);
    }

    public function testReadsIdentityStrategy(): void
    {
        $meta = $this->reader->read(AttachmentFixture::class);
        self::assertSame('identity', $meta->idColumn->idStrategy);
        self::assertTrue($meta->idColumn->generated);
    }

    public function testReadsColumns(): void
    {
        $meta  = $this->reader->read(NotificationFixture::class);
        $names = array_map(fn($c) => $c->columnName, $meta->columns);

        self::assertContains('tenant_id', $names);
        self::assertContains('status', $names);
        self::assertContains('created_at', $names);
    }

    public function testInsertableButNotUpdatable(): void
    {
        $meta = $this->reader->read(NotificationFixture::class);
        $col  = $meta->columnForProperty('createdAt');

        self::assertNotNull($col);
        self::assertTrue($col->insertable);
        self::assertFalse($col->updatable);
    }

    public function testReadsRelation(): void
    {
        $meta = $this->reader->read(NotificationFixture::class);

        self::assertCount(1, $meta->relations);
        self::assertSame('attachments', $meta->relations[0]->propertyName);
        self::assertSame(Relation::HAS_MANY, $meta->relations[0]->type);
        self::assertSame(AttachmentFixture::class, $meta->relations[0]->targetEntity);
        self::assertSame('lazy', $meta->relations[0]->fetch);
    }

    public function testReadsLifecycleCallbacks(): void
    {
        $meta = $this->reader->read(NotificationFixture::class);
        self::assertContains('onPrePersist', $meta->callbacksFor('prePersist'));
    }

    public function testThrowsOnMissingEntityAttribute(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionCode(5201);

        $this->reader->read(NoEntityAttributeFixture::class);
    }

    public function testMetadataRegistryCachesResult(): void
    {
        $registry = new MetadataRegistry($this->reader);

        $first  = $registry->get(NotificationFixture::class);
        $second = $registry->get(NotificationFixture::class);

        self::assertSame($first, $second);
    }

    public function testWarmUp(): void
    {
        $registry = new MetadataRegistry($this->reader);
        $registry->warmUp([NotificationFixture::class, AttachmentFixture::class]);

        self::assertTrue($registry->has(NotificationFixture::class));
        self::assertTrue($registry->has(AttachmentFixture::class));
    }

    public function testEntityAttributeOnAClassThatIsNoEntityIsRefused(): void
    {
        $this->expectException(\KaririCode\ORM\Exception\MappingException::class);
        $this->expectExceptionCode(5210);
        (new AttributeReader())->read(NotAnEntityFixture::class);
    }
}
