<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Bulk;

use KaririCode\ORM\Bulk\BulkOperator;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Hydration\TypeRegistry;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\ColumnMetadata;
use KaririCode\ORM\Mapping\AttributeReader;
use KaririCode\ORM\Mapping\MetadataRegistry;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

// ── BulkOperatorTest ─────────────────────────────────────────────────

final class BulkOperatorTest extends TestCase
{
    private MockObject&DatabaseConnection       $connection;
    private MetadataRegistry $metadata;
    private BulkOperator                $bulk;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(DatabaseConnection::class);
        $this->metadata   = new MetadataRegistry(new AttributeReader());

        $this->bulk = new BulkOperator(
            $this->connection,
            $this->metadata,
            new ReadonlyHydrator(new TypeRegistry()),
        );
    }

    public function testInsertReturnsZeroForEmptyArray(): void
    {
        self::assertSame(0, $this->bulk->insert([]));
    }

    public function testInsertIssuesSingleMultiRowInsert(): void
    {
        $entities = $this->makeEntities(3);
        $meta     = $this->makeMeta($entities[0]::class);
        $this->metadata->register($meta);

        $this->connection->method('beginTransaction');
        $this->connection->method('commit');
        $this->connection->expects($this->once())
            ->method('execute')
            ->with(
                $this->stringContains('INSERT INTO items'),
                $this->anything(),
            )
            ->willReturn(1);

        $result = $this->bulk->insert($entities);
        self::assertSame(3, $result);
    }

    public function testInsertSplitsIntoChunksWhenOverChunkSize(): void
    {
        $entities = $this->makeEntities(5);
        $meta     = $this->makeMeta($entities[0]::class);
        $this->metadata->register($meta);
        $this->connection->method('beginTransaction');
        $this->connection->method('commit');

        // chunk size = 2 → 3 INSERT statements for 5 entities
        $this->connection->expects($this->exactly(3))
            ->method('execute')
            ->willReturn(1);

        $result = $this->bulk->insert($entities, chunkSize: 2);
        self::assertSame(5, $result);
    }

    public function testDeleteReturnsZeroForEmptyArray(): void
    {
        self::assertSame(0, $this->bulk->delete([]));
    }

    public function testDeleteIssuesSingleDeleteWithInClause(): void
    {
        $entities = $this->makeEntities(3);
        $meta     = $this->makeMeta($entities[0]::class);
        $this->metadata->register($meta);
        $this->connection->method('beginTransaction');
        $this->connection->method('commit');
        $this->connection->expects($this->once())
            ->method('execute')
            ->with($this->stringContains('DELETE FROM'), $this->anything())
            ->willReturn(1);

        $result = $this->bulk->delete($entities);
        self::assertSame(3, $result);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** @return list<Entity> */
    private function makeEntities(int $count): array
    {
        $entities = [];
        for ($i = 0; $i < $count; $i++) {
            $entity = new class implements Entity {
                public string $id   = '';
                public string $name = '';
            };
            $ref = new \ReflectionClass($entity);
            $ref->getProperty('id')->setValue($entity, "uuid-{$i}");
            $ref->getProperty('name')->setValue($entity, "entity-{$i}");
            $entities[] = $entity;
        }
        return $entities;
    }

    /** @param class-string $class */
    private function makeMeta(string $class): ClassMetadata
    {
        return new ClassMetadata(
            class:              $class,
            table:              'items',
            schema:             'public',
            rlsEnabled:         false,
            readOnly:           false,
            idColumn:           new ColumnMetadata('id', 'id', 'uuid', false, true, false, false, true, 'assigned'),
            columns:            [
                new ColumnMetadata('name', 'name', 'string', false, true, true, false),
            ],
            relations:          [],
            embedded:           [],
            lifecycleCallbacks: [],
        );
    }
}
