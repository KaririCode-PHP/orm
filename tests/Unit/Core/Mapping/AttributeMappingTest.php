<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping;

use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Mapping\EmbeddedMetadata;
use KaririCode\ORM\Core\Mapping\RelationMetadata;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\BinStockFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\CaseInsensitiveComparator;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\MoneyFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\ReviewFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\ShelfFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\ShelfProductFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\VersionColumnFixture;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use KaririCode\ORM\Core\Relation\RelationLoadMode;

// ── AttributeMappingTest ─────────────────────────────────────────────

/** The metadata AttributeReader derives from each attribute, field by field. */
final class AttributeMappingTest extends TestCase
{
    #[Test]
    public function theIdKeepsItsColumnTypeStrategyAndSequence(): void
    {
        $meta = (new AttributeReader())->read(ShelfProductFixture::class);

        self::assertSame(
            ['productId', 'product_uuid', 'uuid', false, true, false, true, true, 'identity', 'shelf_products_seq', null],
            self::column($meta->idColumn),
        );
        self::assertSame([], $meta->compositeIdColumns);
    }

    #[Test]
    public function columnsAreReadInDeclarationOrderAndTheVersionIsAddedLast(): void
    {
        $meta = (new AttributeReader())->read(ShelfProductFixture::class);

        self::assertSame([
            ['displayName', 'display_name', 'string', false, true, true, false, false, 'assigned', null, null],
            ['unitLabel', 'unit_label', 'json', true, false, false, true, false, 'assigned', null, CaseInsensitiveComparator::class],
            ['removedAt', 'removed_at', 'datetime_immutable', true, true, true, false, false, 'assigned', null, null],
            ['revision', 'row_version', 'int', false, false, false, false, false, 'assigned', null, null],
        ], array_map(self::column(...), $meta->columns));
        self::assertSame(['revision', 'row_version'], [$meta->versionProperty, $meta->versionColumn]);
    }

    #[Test]
    public function aVersionThatIsAlsoAColumnIsNotAddedTwice(): void
    {
        $meta = (new AttributeReader())->read(VersionColumnFixture::class);

        self::assertSame([
            ['name', 'name', 'string', false, true, true, false, false, 'assigned', null, null],
            ['version', 'version', 'int', false, true, true, false, false, 'assigned', null, null],
        ], array_map(self::column(...), $meta->columns));
        self::assertSame(['version', 'version'], [$meta->versionProperty, $meta->versionColumn]);
    }

    #[Test]
    public function relationsDefaultTheirForeignKeyToTheTargetName(): void
    {
        $meta = (new AttributeReader())->read(ShelfProductFixture::class);

        self::assertSame([
            ['reviews', Relation::HAS_MANY, ReviewFixture::class, 'review_fixture_id', 'id', RelationLoadMode::LAZY],
            ['shelf', Relation::BELONGS_TO, ShelfFixture::class, 'shelf_ref', 'id', RelationLoadMode::LAZY],
        ], array_map(
            static fn(RelationMetadata $r): array => [$r->propertyName, $r->type, $r->targetEntity, $r->foreignKey, $r->ownerKey, $r->fetch],
            $meta->relations,
        ));
    }

    #[Test]
    public function embeddedObjectsKeepTheirPrefixAndNullability(): void
    {
        $meta = (new AttributeReader())->read(ShelfProductFixture::class);

        self::assertSame([
            ['price', MoneyFixture::class, 'price_', false],
            ['cost', MoneyFixture::class, 'cost_', true],
        ], array_map(
            static fn(EmbeddedMetadata $e): array => [$e->propertyName, $e->class, $e->prefix, $e->nullable],
            $meta->embedded,
        ));
    }

    #[Test]
    public function classAttributesAndCallbacks(): void
    {
        $meta = (new AttributeReader())->read(ShelfProductFixture::class);

        self::assertSame(['shelf_products', 'shop', 'shop.shelf_products'], [$meta->table, $meta->schema, $meta->qualifiedTable()]);
        self::assertSame(['products', 900], [$meta->cacheRegion, $meta->cacheTtl]);
        self::assertSame(['removed_at', ['reviews']], [$meta->softDeleteColumn, $meta->softDeleteCascade]);
        self::assertSame(['kind', ['book' => ShelfProductFixture::class]], [$meta->discriminator?->column, $meta->discriminator?->map]);
        self::assertSame(['prePersist' => ['stamp'], 'postLoad' => ['warm', 'index']], $meta->lifecycleCallbacks);
    }

    #[Test]
    public function aCompositeKeyIsReadPropertyByPropertyAndNotAsColumns(): void
    {
        $meta = (new AttributeReader())->read(BinStockFixture::class);

        self::assertSame([
            ['warehouse', 'warehouse_code', 'string', false, true, false, false, true, 'assigned', null, null],
            ['binNumber', 'bin_number', 'int', false, false, false, false, true, 'assigned', null, null],
        ], array_map(self::column(...), $meta->compositeIdColumns));
        self::assertSame('warehouse_code', $meta->idColumn->columnName);
        self::assertSame(['quantity'], array_map(static fn(ColumnMetadata $c): string => $c->columnName, $meta->columns));
    }

    #[Test]
    public function withoutTheOptionalAttributesNothingIsSet(): void
    {
        $meta = (new AttributeReader())->read(BinStockFixture::class);

        self::assertSame(
            [null, null, null, [], null, null, null, []],
            [$meta->cacheRegion, $meta->cacheTtl, $meta->softDeleteColumn, $meta->softDeleteCascade, $meta->versionProperty, $meta->versionColumn, $meta->discriminator, $meta->lifecycleCallbacks],
        );
    }

    /** @return list<mixed> */
    private static function column(ColumnMetadata $c): array
    {
        return [$c->propertyName, $c->columnName, $c->type, $c->nullable, $c->insertable, $c->updatable, $c->generated, $c->isId, $c->idStrategy, $c->sequenceName, $c->comparator];
    }
}
