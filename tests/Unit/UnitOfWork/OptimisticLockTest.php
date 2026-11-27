<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\UnitOfWork;

use KaririCode\ORM\Behavior\BehaviorRegistry;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Exception\OptimisticLockException;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Hydration\TypeRegistry;
use KaririCode\ORM\Identity\IdentityMap;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\ColumnMetadata;
use KaririCode\ORM\Mapping\AttributeReader;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Outbox\OutboxWriter;
use KaririCode\ORM\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\UnitOfWork\UnitOfWork;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

// ── OptimisticLockTest ───────────────────────────────────────────────

final class OptimisticLockTest extends TestCase
{
    private MockObject&DatabaseConnection       $connection;
    private MetadataRegistry $metadata;
    private UnitOfWork                  $uow;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(DatabaseConnection::class);
        $this->metadata   = new MetadataRegistry(new AttributeReader());
        $hydrator         = new ReadonlyHydrator(new TypeRegistry());

        $this->uow = new UnitOfWork(
            $this->connection,
            $this->metadata,
            new IdentityMap(),
            $hydrator,
            new SnapshotComparer($hydrator),
            new OutboxWriter(),
            new BehaviorRegistry(),
        );
    }

    public function testFlushThrowsOptimisticLockExceptionWhenRowCountIsZero(): void
    {
        $entity = $this->makeVersionedEntity(version: 3);
        $meta   = $this->makeVersionedMeta($entity::class);

        $this->metadata->register($meta);

        // Simulate UPDATE returning 0 rows (concurrent modification)

        $this->connection->method('beginTransaction');
        $this->connection->method('rollBack');
        $this->connection->method('execute')->willReturn(0);

        // Track the entity as managed with a snapshot
        $hydrator  = new ReadonlyHydrator(new TypeRegistry());
        $snapshot  = ['id' => 'uuid-1', 'name' => 'original', 'version' => 3];
        $this->uow->trackManaged($entity, $snapshot);

        // Mutate entity to create dirty state
        $ref = new \ReflectionClass($entity);
        $ref->getProperty('name')->setValue($entity, 'modified');

        $this->expectException(OptimisticLockException::class);
        $this->uow->flush();
    }

    public function testFlushSucceedsWhenRowCountIsOne(): void
    {
        $entity = $this->makeVersionedEntity(version: 1);
        $meta   = $this->makeVersionedMeta($entity::class);

        $this->metadata->register($meta);

        $this->connection->method('beginTransaction');
        $this->connection->method('commit');
        $this->connection->method('execute')->willReturn(1);

        $snapshot = ['id' => 'uuid-1', 'name' => 'original', 'version' => 1];
        $this->uow->trackManaged($entity, $snapshot);

        $ref = new \ReflectionClass($entity);
        $ref->getProperty('name')->setValue($entity, 'updated');

        $this->uow->flush(); // Must not throw
        $this->addToAssertionCount(1);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function makeVersionedEntity(int $version): Entity
    {
        $entity = new class implements Entity {
            public string $id      = 'uuid-1';
            public string $name    = 'original';
            public int    $version = 0;
        };
        (new \ReflectionClass($entity))->getProperty('version')->setValue($entity, $version);
        return $entity;
    }

    /** @param class-string $class */
    private function makeVersionedMeta(string $class): ClassMetadata
    {
        return new ClassMetadata(
            class:             $class,
            table:             'items',
            schema:            'public',
            rlsEnabled:        false,
            readOnly:          false,
            idColumn:          new ColumnMetadata('id', 'id', 'uuid', false, true, false, false, true, 'assigned'),
            columns:           [
                new ColumnMetadata('name', 'name', 'string', false, true, true, false),
                new ColumnMetadata('version', 'version', 'int', false, true, true, false),
            ],
            relations:         [],
            embedded:          [],
            lifecycleCallbacks:[],
            versionProperty:   'version',
            versionColumn:     'version',
        );
    }
}
