<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\UnitOfWork;

use KaririCode\ORM\Attribute\SoftDeletable;
use KaririCode\ORM\Behavior\BehaviorRegistry;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Exception\OptimisticLockException;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Hydration\TypeRegistry;
use KaririCode\ORM\Identity\IdentityMap;
use KaririCode\ORM\Mapping\AttributeReader;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\ColumnMetadata;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Outbox\OutboxWriter;
use KaririCode\ORM\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\UnitOfWork\UnitOfWork;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

// ── SoftDeleteTest ───────────────────────────────────────────────────

final class SoftDeleteTest extends TestCase
{
    private MockObject&DatabaseConnection        $connection;
    private MetadataRegistry  $metadata;
    private UnitOfWork                   $uow;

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

    public function testScheduleDeleteIssuesSoftDeleteUpdateForSoftDeletableEntity(): void
    {
        $entity = $this->makeSoftDeletableEntity();
        $meta   = $this->makeSoftDeletableMeta($entity::class);

        $this->metadata->register($meta);

        // Must be UPDATE, not DELETE
        $this->connection->expects($this->once())
            ->method('execute')
            ->with(
                $this->stringContains('UPDATE'),
                $this->anything(),
            )
            ->willReturn(1);

        $this->connection->method('beginTransaction');
        $this->connection->method('commit');

        $this->uow->scheduleDelete($entity);
        $this->uow->flush();
    }

    public function testForceDeleteIssuesTrueDeleteEvenForSoftDeletableEntity(): void
    {
        $entity = $this->makeSoftDeletableEntity();
        $meta   = $this->makeSoftDeletableMeta($entity::class);

        $this->metadata->register($meta);

        // Must be DELETE
        $this->connection->expects($this->once())
            ->method('execute')
            ->with(
                $this->stringContains('DELETE'),
                $this->anything(),
            )
            ->willReturn(1);

        $this->connection->method('beginTransaction');
        $this->connection->method('commit');

        $this->uow->scheduleForceDelete($entity);
        $this->uow->flush();
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function makeSoftDeletableEntity(): Entity
    {
        return new class implements Entity {
            public string $id = 'test-uuid';
            public ?\DateTimeImmutable $deletedAt = null;
        };
    }

    /** @param class-string $class */
    private function makeSoftDeletableMeta(string $class): ClassMetadata
    {
        return new ClassMetadata(
            class:              $class,
            table:              'entities',
            schema:             'public',
            rlsEnabled:         false,
            readOnly:           false,
            idColumn:           new ColumnMetadata('id', 'id', 'uuid', false, true, false, false, true, 'assigned'),
            columns:            [
                new ColumnMetadata('deletedAt', 'deleted_at', 'datetime_immutable', true, true, true, false),
            ],
            relations:          [],
            embedded:           [],
            lifecycleCallbacks: [],
            softDeleteColumn:   'deleted_at',
        );
    }
}
