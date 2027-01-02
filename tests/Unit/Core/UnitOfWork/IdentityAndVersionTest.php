<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork;

use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\AssignedKeyFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\GeneratedKeyFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\LooseVersionFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\OrderLineFixture;
use KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture\TrashableFixture;
use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

// ── IdentityAndVersionTest ───────────────────────────────────────────

/**
 * The key an INSERT leaves in the IdentityMap, the version an UPDATE
 * expects and writes back, and what counts as pending work.
 */
final class IdentityAndVersionTest extends TestCase
{
    private IdentityMap $identityMap;

    /** @var list<array{string, array<string, mixed>}> */
    private array $statements = [];

    protected function setUp(): void
    {
        $this->identityMap = new IdentityMap();
        $this->statements  = [];
    }

    #[Test]
    public function aNumericGeneratedKeyIsReadBackAsAnInteger(): void
    {
        $entity = new GeneratedKeyFixture('a');
        $uow    = $this->unitOfWork($this->recording($this->generating('42')));

        $uow->scheduleInsert($entity);
        $uow->flush();

        self::assertSame(42, $entity->id);
        self::assertSame($entity, $this->identityMap->get(GeneratedKeyFixture::class, 42));
    }

    #[Test]
    public function aGeneratedKeyThatIsNotNumericStaysAString(): void
    {
        $entity = new GeneratedKeyFixture('a');
        $uow    = $this->unitOfWork($this->recording($this->generating('k-7f')));

        $uow->scheduleInsert($entity);
        $uow->flush();

        self::assertSame('k-7f', $entity->id);
        self::assertSame($entity, $this->identityMap->get(GeneratedKeyFixture::class, 'k-7f'));
    }

    #[Test]
    public function anAssignedKeyIsTakenFromTheRowWithoutAskingTheDriver(): void
    {
        $connection = $this->createMock(DatabaseConnection::class);
        $connection->expects(self::never())->method('lastInsertId');
        $entity = new AssignedKeyFixture(5, 'a');
        $uow    = $this->unitOfWork($this->recording($connection));

        $uow->scheduleInsert($entity);
        $uow->flush();

        self::assertSame($entity, $this->identityMap->get(AssignedKeyFixture::class, 5));
        self::assertSame(
            ['INSERT INTO assigned_keys (id, name) VALUES (:id, :name)', ['id' => 5, 'name' => 'a']],
            $this->statements[0] ?? null,
        );
    }

    #[Test]
    public function aCompositeKeyIsKeptUnderEveryKeyColumn(): void
    {
        $connection = $this->createMock(DatabaseConnection::class);
        $connection->expects(self::never())->method('lastInsertId');
        $entity = new OrderLineFixture(9, 2, 'SKU-1');
        $uow    = $this->unitOfWork($this->recording($connection));

        $uow->scheduleInsert($entity);
        $uow->flush();

        self::assertSame($entity, $this->identityMap->get(OrderLineFixture::class, ['order_id' => 9, 'line_no' => 2]));
    }

    #[Test]
    public function aForceDeletedEntityIsRemovedFromTheIdentityMap(): void
    {
        $entity = new AssignedKeyFixture(5, 'a');
        $this->identityMap->store(AssignedKeyFixture::class, 5, $entity);
        $uow = $this->unitOfWork($this->recording($this->generating('')));

        $uow->scheduleForceDelete($entity);
        $uow->flush();

        self::assertNull($this->identityMap->get(AssignedKeyFixture::class, 5));
        self::assertSame(
            ['DELETE FROM assigned_keys WHERE id = :del_id', ['del_id' => 5]],
            $this->statements[0] ?? null,
        );
    }

    /** As when a repository of the application reads the same object again: nothing was sent for its second removal. */
    #[Test]
    public function anEntityThatIsTrackedAgainAfterItsRemovalHasARow(): void
    {
        $entity = new AssignedKeyFixture(7, 'rent');
        $uow    = $this->unitOfWork($this->recording(self::createStub(DatabaseConnection::class)));
        foreach ([1, 2] as $removals) {
            $uow->trackManaged($entity, ['id' => 7, 'name' => 'rent']);
            $uow->scheduleDelete($entity);
            $uow->flush();

            self::assertCount($removals, $this->statements);
        }
    }

    #[Test]
    public function aVersionNeverSetCountsAsZero(): void
    {
        $entity = new LooseVersionFixture(1, 'before');
        $uow    = $this->unitOfWork($this->recording($this->generating('')));
        $uow->trackManaged($entity, ['id' => 1, 'name' => 'before', 'version' => null]);

        $entity->name = 'after';
        $uow->flush();

        self::assertSame(
            ['UPDATE loose_versions SET name = :__set_name, version = version + 1 WHERE id = :__where_id AND version = :__version_expected', ['__set_name' => 'after', '__where_id' => 1, '__version_expected' => 0]],
            $this->statements[0] ?? null,
        );
        self::assertSame(1, $entity->version);
    }

    #[Test]
    public function aNumericStringVersionIsReadAsAnInteger(): void
    {
        $entity          = new LooseVersionFixture(1, 'before');
        $entity->version = '3';
        $uow             = $this->unitOfWork($this->recording($this->generating('')));
        $uow->trackManaged($entity, ['id' => 1, 'name' => 'before', 'version' => 3]);

        $entity->name = 'after';
        $uow->flush();

        self::assertSame(3, $this->statements[0][1]['__version_expected'] ?? null);
        self::assertSame(4, $entity->version);
    }

    #[Test]
    public function eachKindOfScheduledWorkMakesTheUnitOfWorkNonEmpty(): void
    {
        $uow = $this->unitOfWork($this->recording($this->generating('')));
        self::assertTrue($uow->isEmpty());

        $uow->scheduleInsert(new AssignedKeyFixture(1, 'a'));
        self::assertFalse($uow->isEmpty());
        $uow->reset();
        self::assertTrue($uow->isEmpty());

        $uow->trackManaged(new AssignedKeyFixture(2, 'b'), ['id' => 2, 'name' => 'b']);
        self::assertFalse($uow->isEmpty());
        $uow->reset();

        $uow->scheduleDelete(new AssignedKeyFixture(3, 'c'));
        self::assertFalse($uow->isEmpty());
        $uow->reset();

        $uow->scheduleForceDelete(new AssignedKeyFixture(4, 'd'));
        self::assertFalse($uow->isEmpty());
        $uow->reset();

        $uow->scheduleRestore(new TrashableFixture(5));
        self::assertFalse($uow->isEmpty());
        $uow->reset();
        self::assertTrue($uow->isEmpty());
    }

    #[Test]
    public function pendingChangesListEachScheduledEntityOnce(): void
    {
        $uow      = $this->unitOfWork($this->recording($this->generating('')));
        $inserted = new AssignedKeyFixture(1, 'a');
        $changed  = new AssignedKeyFixture(2, 'b');
        $clean    = new AssignedKeyFixture(3, 'c');
        $removed  = new AssignedKeyFixture(4, 'd');
        $purged   = new AssignedKeyFixture(5, 'e');
        $restored = new TrashableFixture(6);

        $uow->scheduleInsert($inserted);
        $uow->trackManaged($changed, ['id' => 2, 'name' => 'b']);
        $uow->trackManaged($clean, ['id' => 3, 'name' => 'c']);
        $uow->scheduleDelete($removed);
        $uow->scheduleForceDelete($purged);
        $uow->scheduleRestore($restored);
        $changed->name = 'b, edited';

        self::assertSame(
            ['inserts' => [$inserted], 'updates' => [$changed], 'deletes' => [$removed], 'restores' => [$restored], 'forceDeletes' => [$purged]],
            $uow->pendingChanges(),
        );
        self::assertTrue($uow->isDirty($changed));
        self::assertFalse($uow->isDirty($clean));
        self::assertFalse($uow->isDirty($inserted), 'an entity never loaded has no snapshot to differ from');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** A connection whose lastInsertId() answers the given key. */
    private function generating(string $lastInsertId): Stub&DatabaseConnection
    {
        $connection = self::createStub(DatabaseConnection::class);
        $connection->method('lastInsertId')->willReturn($lastInsertId);

        return $connection;
    }

    /** Records every statement the connection is given; each affects one row. */
    private function recording(Stub&DatabaseConnection $connection): DatabaseConnection
    {
        $connection->method('execute')->willReturnCallback(function (string $sql, array $bindings): int {
            /** @var array<string, mixed> $bindings */
            $this->statements[] = [$sql, $bindings];

            return 1;
        });

        return $connection;
    }

    private function unitOfWork(DatabaseConnection $connection): UnitOfWork
    {
        $hydrator = new ReadonlyHydrator(new TypeRegistry());

        return new UnitOfWork(
            connection: $connection,
            metadata: new MetadataRegistry(new AttributeReader()),
            identityMap: $this->identityMap,
            hydrator: $hydrator,
            comparer: new SnapshotComparer($hydrator),
            outbox: new OutboxWriter(),
            behaviors: new BehaviorRegistry(),
        );
    }
}
