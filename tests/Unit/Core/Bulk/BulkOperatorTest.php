<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Bulk;

use KaririCode\ORM\Core\Bulk\BulkOperator;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Schema\Dialect\MySqlDialect;
use KaririCode\ORM\Tests\Integration\Core\Cache\Fixture\CurrencyFixture;
use KaririCode\ORM\Tests\Integration\Sequence\Fixture\InvoiceFixture;
use KaririCode\ORM\Tests\Unit\Core\Bulk\Fixture\EvictionRecorder;
use KaririCode\ORM\Tests\Unit\Core\Bulk\Fixture\SkuFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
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

    #[Test]
    public function insertReturnsZeroForEmptyArray(): void
    {
        self::assertSame(0, $this->bulk->insert([]));
    }

    #[Test]
    public function insertIssuesSingleMultiRowInsert(): void
    {
        $entities = $this->makeEntities(3);
        $meta     = $this->makeMeta($entities[0]::class);
        $this->metadata->register($meta);

        $this->connection->method('beginTransaction');
        $this->connection->method('commit');
        $this->connection->expects($this->once())
            ->method('execute')
            ->with(
                self::stringContains('INSERT INTO items'),
                self::anything(),
            )
            ->willReturn(1);

        $result = $this->bulk->insert($entities);
        self::assertSame(3, $result);
    }

    #[Test]
    public function insertAndUpsertGiveSequenceEntitiesTheirIdsFirst(): void
    {
        $answers    = [['id' => 7], ['id' => 8], ['id' => 9]];
        $statements = [];
        $connection = self::createStub(DatabaseConnection::class);
        $connection->method('driverName')->willReturn('pgsql');
        $connection->method('fetchOne')->willReturnCallback(static function () use (&$answers): ?array {
            return array_shift($answers);
        });
        $connection->method('execute')->willReturnCallback(static function (string $sql, array $bindings = []) use (&$statements): int {
            $statements[] = $bindings;

            return 1;
        });
        $bulk     = new BulkOperator($connection, new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry()));
        $invoices = [new InvoiceFixture('B-1'), new InvoiceFixture('B-2')];

        $bulk->insert($invoices);
        $upserted = [new InvoiceFixture('B-3')];
        $bulk->upsert(entities: $upserted, conflictColumns: ['id']);

        self::assertSame([7, 8, 9], [$invoices[0]->id, $invoices[1]->id, $upserted[0]->id]);
        self::assertSame([7, 8], [$statements[0]['r0_id'] ?? null, $statements[0]['r1_id'] ?? null], 'the INSERT writes the ids');
    }

    #[Test]
    public function updateDeleteAndUpsertEvictTheClassFromTheCacheOfTheCopy(): void
    {
        $connection = self::createStub(DatabaseConnection::class);
        $connection->method('driverName')->willReturn('sqlite');
        $connection->method('execute')->willReturn(1);
        $connection->method('afterCommit')->willReturnCallback(static fn(\Closure $callback): mixed => $callback());
        $recorder = new EvictionRecorder();
        $plain    = new BulkOperator($connection, new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry()));
        $cached   = $plain->withCache($recorder);
        $real     = new CurrencyFixture('BRL', 'Real');

        $plain->update([$real], ['name']);
        self::assertSame([], $recorder->evictedClasses, 'withCache() leaves the original alone');

        $cached->insert([new CurrencyFixture('EUR', 'Euro')]);
        self::assertSame([], $recorder->evictedClasses, 'an insert changes no cached row');

        $cached->update([$real], ['name']);
        $cached->delete([$real]);
        $cached->upsert(entities: [$real], conflictColumns: ['code']);
        self::assertSame([CurrencyFixture::class, CurrencyFixture::class, CurrencyFixture::class], $recorder->evictedClasses);
    }

    #[Test]
    public function aGivenDialectWinsOverTheDriver(): void
    {
        $statements = [];
        $connection = self::createStub(DatabaseConnection::class);
        $connection->method('driverName')->willReturn('pgsql');
        $connection->method('execute')->willReturnCallback(static function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 1;
        });
        $bulk = new BulkOperator($connection, new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry()), new MySqlDialect());

        $bulk->upsert(entities: [new SkuFixture(1, 'Anvil')], conflictColumns: ['id']);

        self::assertStringContainsString(' ON DUPLICATE KEY UPDATE ', $statements[0] ?? '');
    }

    #[Test]
    public function insertSplitsIntoChunksWhenOverChunkSize(): void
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

    #[Test]
    public function deleteReturnsZeroForEmptyArray(): void
    {
        self::assertSame(0, $this->bulk->delete([]));
    }

    #[Test]
    public function deleteIssuesSingleDeleteWithInClause(): void
    {
        $entities = $this->makeEntities(3);
        $meta     = $this->makeMeta($entities[0]::class);
        $this->metadata->register($meta);
        $this->connection->method('beginTransaction');
        $this->connection->method('commit');
        $this->connection->expects($this->once())
            ->method('execute')
            ->with(self::stringContains('DELETE FROM'), self::anything())
            ->willReturn(1);

        $result = $this->bulk->delete($entities);
        self::assertSame(3, $result);
    }

    /**
     * Each operation called with its default chunk size and with an explicit one.
     *
     * @return iterable<string, array{\Closure(BulkOperator, Entity...): int, \Closure(BulkOperator, int, Entity...): int}>
     */
    public static function operations(): iterable
    {
        yield 'insert' => [
            static fn(BulkOperator $bulk, Entity ...$entities): int => $bulk->insert(array_values($entities)),
            static fn(BulkOperator $bulk, int $chunk, Entity ...$entities): int => $bulk->insert(array_values($entities), $chunk),
        ];
        yield 'update' => [
            static fn(BulkOperator $bulk, Entity ...$entities): int => $bulk->update(array_values($entities), ['name']),
            static fn(BulkOperator $bulk, int $chunk, Entity ...$entities): int => $bulk->update(array_values($entities), ['name'], $chunk),
        ];
        yield 'delete' => [
            static fn(BulkOperator $bulk, Entity ...$entities): int => $bulk->delete(array_values($entities)),
            static fn(BulkOperator $bulk, int $chunk, Entity ...$entities): int => $bulk->delete(array_values($entities), $chunk),
        ];
        yield 'upsert' => [
            static fn(BulkOperator $bulk, Entity ...$entities): int => $bulk->upsert(array_values($entities), ['id']),
            static fn(BulkOperator $bulk, int $chunk, Entity ...$entities): int => $bulk->upsert(array_values($entities), ['id'], null, $chunk),
        ];
    }

    /**
     * @param \Closure(BulkOperator, Entity...): int $withDefault
     * @param \Closure(BulkOperator, int, Entity...): int $withChunk
     */
    #[DataProvider('operations')]
    #[Test]
    public function chunksHoldFiveHundredRowsUnlessToldOtherwise(\Closure $withDefault, \Closure $withChunk): void
    {
        $statements = new \ArrayObject();
        $connection = $this->createMock(DatabaseConnection::class);
        $connection->expects(self::exactly(4))->method('beginTransaction');
        $connection->expects(self::exactly(4))->method('commit');
        $connection->method('execute')->willReturnCallback(static function (string $sql) use ($statements): int {
            $statements->append($sql);

            return 1;
        });
        $bulk = new BulkOperator($connection, new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry()));

        self::assertSame(500, $withDefault($bulk, ...self::skus(500)));
        self::assertCount(1, $statements, '500 rows fit one statement');
        self::assertSame(501, $withDefault($bulk, ...self::skus(501)));
        self::assertCount(3, $statements, 'the 501st row starts a second one');
        self::assertSame(1, $withChunk($bulk, 1, ...self::skus(1)), 'one row is a valid chunk; the first entity names the class');
        self::assertSame(2, $withChunk($bulk, 1, ...self::skus(2)));
        self::assertCount(6, $statements);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** @return list<Entity> */
    private static function skus(int $count): array
    {
        return array_map(static fn(int $id): Entity => new SkuFixture($id, "sku-{$id}"), range(1, $count));
    }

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

    /** @param class-string<Entity> $class */
    private function makeMeta(string $class): ClassMetadata
    {
        return new ClassMetadata(
            class: $class,
            table: 'items',
            schema: 'public',
            rlsEnabled: false,
            readOnly: false,
            idColumn: new ColumnMetadata('id', 'id', 'uuid', false, true, false, false, true, 'assigned'),
            columns: [
                new ColumnMetadata('name', 'name', 'string', false, true, true, false),
            ],
            relations: [],
            embedded: [],
            lifecycleCallbacks: [],
        );
    }
}
