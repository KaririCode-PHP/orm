<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork;

use KaririCode\ORM\Attribute\SoftDeletable;
use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Exception\OptimisticLockException;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use PHPUnit\Framework\Attributes\Test;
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

    #[Test]
    public function scheduleDeleteIssuesSoftDeleteUpdateForSoftDeletableEntity(): void
    {
        $entity = $this->makeSoftDeletableEntity();
        $meta   = $this->makeSoftDeletableMeta($entity::class);

        $this->metadata->register($meta);

        // Must be UPDATE, not DELETE
        $this->connection->expects($this->once())
            ->method('execute')
            ->with(
                self::stringContains('UPDATE'),
                self::anything(),
            )
            ->willReturn(1);

        $this->connection->method('beginTransaction');
        $this->connection->method('commit');

        $this->uow->scheduleDelete($entity);
        $this->uow->flush();
    }

    #[Test]
    public function forceDeleteIssuesTrueDeleteEvenForSoftDeletableEntity(): void
    {
        $entity = $this->makeSoftDeletableEntity();
        $meta   = $this->makeSoftDeletableMeta($entity::class);

        $this->metadata->register($meta);

        // Must be DELETE
        $this->connection->expects($this->once())
            ->method('execute')
            ->with(
                self::stringContains('DELETE'),
                self::anything(),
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

    /** @param class-string<\KaririCode\ORM\Contract\Entity> $class */
    private function makeSoftDeletableMeta(string $class): ClassMetadata
    {
        return new ClassMetadata(
            class: $class,
            table: 'entities',
            schema: 'public',
            rlsEnabled: false,
            readOnly: false,
            idColumn: new ColumnMetadata('id', 'id', 'uuid', false, true, false, false, true, 'assigned'),
            columns: [
                new ColumnMetadata('deletedAt', 'deleted_at', 'datetime_immutable', true, true, true, false),
            ],
            relations: [],
            embedded: [],
            lifecycleCallbacks: [],
            softDeleteColumn: 'deleted_at',
        );
    }
}
