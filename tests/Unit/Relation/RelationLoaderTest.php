<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Relation;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Hydration\TypeRegistry;
use KaririCode\ORM\Identity\IdentityMap;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\ColumnMetadata;
use KaririCode\ORM\Mapping\AttributeReader;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Mapping\RelationMetadata;
use KaririCode\ORM\Relation\RelationLoader;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

// ── RelationLoaderTest ───────────────────────────────────────────────

final class RelationLoaderTest extends TestCase
{
    private MockObject&DatabaseConnection       $connection;
    private MetadataRegistry $metadata;
    private RelationLoader               $loader;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(DatabaseConnection::class);
        $this->metadata   = new MetadataRegistry(new AttributeReader());
        $hydrator         = new ReadonlyHydrator(new TypeRegistry());

        $this->loader = new RelationLoader(
            $this->metadata,
            $hydrator,
            new IdentityMap(),
            $this->connection,
        );
    }

    public function testLoadEagerIsNoOpForEmptyArray(): void
    {
        $this->connection->expects($this->never())->method('fetchAll');
        $this->loader->loadEager([], 'tags');
        $this->addToAssertionCount(1);
    }

    public function testLoadEagerHasManyIssuesSingleBatchQuery(): void
    {
        $parent1 = $this->makeParent('uuid-a');
        $parent2 = $this->makeParent('uuid-b');

        $parentMeta = $this->makeParentMeta();
        $childMeta  = $this->makeChildMeta();

        $this->metadata->register($parentMeta);
        $this->metadata->register($childMeta);

        // Expect exactly one SELECT with IN clause for both parent ids
        $this->connection->expects($this->once())
            ->method('fetchAll')
            ->with($this->stringContains('WHERE parent_id IN'))
            ->willReturn([
                ['id' => 'child-1', 'parent_id' => 'uuid-a', 'label' => 'Alpha'],
                ['id' => 'child-2', 'parent_id' => 'uuid-a', 'label' => 'Beta'],
                ['id' => 'child-3', 'parent_id' => 'uuid-b', 'label' => 'Gamma'],
            ]);

        $this->loader->loadEager([$parent1, $parent2], 'children');

        $ref = new \ReflectionClass($parent1);
        /** @var list<ChildEntity> $children1 */
        $children1 = $ref->getProperty('children')->getValue($parent1);
        self::assertCount(2, $children1);

        $ref2 = new \ReflectionClass($parent2);
        /** @var list<ChildEntity> $children2 */
        $children2 = $ref2->getProperty('children')->getValue($parent2);
        self::assertCount(1, $children2);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function makeParent(string $id): ParentEntity
    {
        $e = new ParentEntity();
        (new \ReflectionClass($e))->getProperty('id')->setValue($e, $id);
        return $e;
    }

    private function makeParentMeta(): ClassMetadata
    {
        return new ClassMetadata(
            class:              ParentEntity::class,
            table:              'parents',
            schema:             'public',
            rlsEnabled:         false,
            readOnly:           false,
            idColumn:           new ColumnMetadata('id', 'id', 'uuid', false, true, false, false, true, 'assigned'),
            columns:            [],
            relations:          [
                new RelationMetadata(
                    propertyName:    'children',
                    type:            'hasMany',
                    targetEntity:    ChildEntity::class,
                    foreignKey:      'parent_id',
                    ownerKey:        'id',
                    fetch:           'lazy',
                    cascade:         [],
                    pivotTable:      null,
                    pivotForeignKey: null,
                    pivotRelatedKey: null,
                    polymorphic:     false,
                    morphType:       null,
                    morphClass:      null,
                ),
            ],
            embedded:           [],
            lifecycleCallbacks: [],
        );
    }

    private function makeChildMeta(): ClassMetadata
    {
        return new ClassMetadata(
            class:              ChildEntity::class,
            table:              'children',
            schema:             'public',
            rlsEnabled:         false,
            readOnly:           false,
            idColumn:           new ColumnMetadata('id', 'id', 'uuid', false, true, false, false, true, 'assigned'),
            columns:            [
                new ColumnMetadata('parentId', 'parent_id', 'uuid', false, true, true, false),
                new ColumnMetadata('label',    'label',     'string', false, true, true, false),
            ],
            relations:          [],
            embedded:           [],
            lifecycleCallbacks: [],
        );
    }
}

// ── Fixtures ─────────────────────────────────────────────────────────

final class ParentEntity implements Entity
{
    public string $id       = '';
    public array  $children = [];
}

final class ChildEntity implements Entity
{
    public string $id       = '';
    public string $parentId = '';
    public string $label    = '';
}
