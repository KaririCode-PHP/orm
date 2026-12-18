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
use KaririCode\ORM\Tests\Integration\Sequence\Fixture\PooledInvoiceFixture;
use KaririCode\ORM\Core\UnitOfWork\EntityState;
use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── SequenceIdOnPersistTest ──────────────────────────────────────────

/** scheduleInsert() takes the sequence id, and one unit of work keeps one block across persists. */
final class SequenceIdOnPersistTest extends TestCase
{
    #[Test]
    public function persistsShareTheReservedBlock(): void
    {
        $queries    = 0;
        $connection = self::createStub(DatabaseConnection::class);
        $connection->method('driverName')->willReturn('pgsql');
        $connection->method('fetchOne')->willReturnCallback(static function () use (&$queries): array {
            ++$queries;

            return ['id' => 10 * $queries];
        });
        $hydrator   = new ReadonlyHydrator(new TypeRegistry());
        $unitOfWork = new UnitOfWork($connection, new MetadataRegistry(new AttributeReader()), new IdentityMap(), $hydrator, new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry());
        $first      = new PooledInvoiceFixture('P-1');
        $second     = new PooledInvoiceFixture('P-2');

        $unitOfWork->scheduleInsert($first);
        $unitOfWork->scheduleInsert($second);

        self::assertSame([10, 11], [$first->id, $second->id]);
        self::assertSame(1, $queries, 'allocationSize 3: one value for both');
        self::assertSame(EntityState::New, $unitOfWork->stateOf($second));
    }
}
