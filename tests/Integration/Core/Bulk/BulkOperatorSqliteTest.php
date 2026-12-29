<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Bulk;

use KaririCode\ORM\Core\Bulk\BulkOperator;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\QueryDefinitionException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Exception\UnsafeQueryException;
use KaririCode\ORM\Core\Query\UnsafeQueryRule;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Schema\Dialect\SqliteDialect;
use KaririCode\ORM\Tests\Integration\Core\Bulk\Fixture\CounterFixture;
use KaririCode\ORM\Tests\Integration\Core\Bulk\Fixture\ItemFixture;
use KaririCode\ORM\Tests\Integration\Core\Bulk\Fixture\StockLineFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\CountryViewFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\ListingFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\PostFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\PriceFixture;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── BulkOperatorSqliteTest ───────────────────────────────────────────

/** The statements BulkOperator writes, run against SQLite in memory (SPEC-001 §12). */
final class BulkOperatorSqliteTest extends TestCase
{
    private InMemoryQueryLogger $log;
    private Connection $connection;
    private BulkOperator $bulk;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = Databases::sqlite($this->log);
        $this->connection->execute('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT NOT NULL, stock INTEGER NOT NULL)');
        $this->bulk = new BulkOperator(
            connection: $this->connection,
            metadata: new MetadataRegistry(new AttributeReader()),
            hydrator: new ReadonlyHydrator(new TypeRegistry()),
            dialect: new SqliteDialect(),
        );
        $this->log->reset();
    }

    #[Test]
    public function pagedScanAndStreamedWritesDoNotManageTheRows(): void
    {
        $items = static function (): \Generator {
            for ($i = 1; $i <= 17; ++$i) {
                yield new ItemFixture($i, 'item');
            }
        };
        self::assertSame(17, $this->bulk->insertBatches($items(), 4));
        $session = \KaririCode\ORM\Tests\Support\SessionFactory::create($this->connection);
        $repo = $session->getRepository(ItemFixture::class);
        self::assertInstanceOf(\KaririCode\ORM\Core\Repository\AbstractRepository::class, $repo);
        self::assertSame(range(1, 17), array_column(iterator_to_array($repo->scan(4)), 'id'));
        self::assertTrue($session->unitOfWork->isEmpty());
    }

    #[Test]
    public function failureInALaterBatchRollsBackEarlierBatches(): void
    {
        try {
            $this->bulk->insertBatches([new ItemFixture(1, 'a'), new ItemFixture(1, 'b')], 1);
            self::fail('Expected duplicate key');
        } catch (\KaririCode\ORM\Exception\QueryException) {
            self::assertSame([], $this->items());
        }
    }

    #[Test]
    public function anExporterThatFailsDoesNotFailTheWrite(): void
    {
        $broken = new \KaririCode\ORM\Core\Logging\OrmTelemetry(static function (): never {
            throw new \RuntimeException('The collector is away.');
        });
        $db = Databases::sqlite($broken);
        $db->execute('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, stock INTEGER)');
        $session = \KaririCode\ORM\Tests\Support\SessionFactory::create($db, telemetry: $broken);
        $session->persist(new ItemFixture(1, 'a'));
        $session->flush();

        self::assertCount(1, $db->fetchAll('SELECT id FROM items'));
    }

    #[Test]
    public function devTelemetryEmitsTimingsWithoutValuesAndResetsAcrossRequests(): void
    {
        $seen = [];
        $observer = new \KaririCode\ORM\Core\Logging\OrmTelemetry(static function (string $name, float $ms) use (&$seen): void {
            $seen[] = [$name, $ms];
        }, repeatThreshold: 2);
        $db = Databases::sqlite($observer);
        $db->execute('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, stock INTEGER)');
        $db->execute("INSERT INTO items VALUES (1, 'private', 3), (2, 'private', 4)");
        $session = \KaririCode\ORM\Tests\Support\SessionFactory::create($db, telemetry: $observer);
        for ($i = 0; $i < 2; ++$i) {
            $repo = $session->getRepository(ItemFixture::class);
            $repo->find(1);
            $repo->find(1);
            $repo->find(2);
            $session->flush();
            $session->resetForRequest();
        }
        $counts = array_count_values(array_column($seen, 0));
        self::assertSame(2, $counts['orm.possible_n_plus_one']);
        self::assertSame(2, $counts['orm.identity.hit']);
        self::assertSame(2, $counts['orm.flush']);
        self::assertSame(6, $counts['db.query']);
        foreach ($seen as [, $duration]) {
            self::assertGreaterThanOrEqual(0.0, $duration);
        }
    }

    #[Test]
    public function insertWritesOneMultiRowStatementPerChunk(): void
    {
        $inserted = $this->bulk->insert([new ItemFixture(1, 'a', 5), new ItemFixture(2, 'b', 6), new ItemFixture(3, 'c', 7)], chunkSize: 2);

        self::assertSame(3, $inserted);
        self::assertSame([
            [
                'INSERT INTO items (id, name, stock) VALUES (:r0_id, :r0_name, :r0_stock), (:r1_id, :r1_name, :r1_stock)',
                ['r0_id' => 1, 'r0_name' => 'a', 'r0_stock' => 5, 'r1_id' => 2, 'r1_name' => 'b', 'r1_stock' => 6],
            ],
            ['INSERT INTO items (id, name, stock) VALUES (:r0_id, :r0_name, :r0_stock)', ['r0_id' => 3, 'r0_name' => 'c', 'r0_stock' => 7]],
        ], $this->statements());
        self::assertSame([[1, 'a', 5], [2, 'b', 6], [3, 'c', 7]], $this->items());
        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    public function updateWritesTheGivenColumnsOfEachRowWithCaseExpressions(): void
    {
        $this->seed();

        $updated = $this->bulk->update([new ItemFixture(1, 'A', 50), new ItemFixture(2, 'B', 60)], ['name', 'stock']);

        self::assertSame(2, $updated);
        self::assertSame([[
            'UPDATE items SET name = CASE id WHEN :ck_name_0 THEN :vk_name_0 WHEN :ck_name_1 THEN :vk_name_1 ELSE name END, '
            . 'stock = CASE id WHEN :ck_stock_0 THEN :vk_stock_0 WHEN :ck_stock_1 THEN :vk_stock_1 ELSE stock END WHERE id IN (:wk_0, :wk_1)',
            [
                'wk_0' => 1, 'wk_1' => 2,
                'ck_name_0' => 1, 'ck_name_1' => 2, 'vk_name_0' => 'A', 'vk_name_1' => 'B',
                'ck_stock_0' => 1, 'ck_stock_1' => 2, 'vk_stock_0' => 50, 'vk_stock_1' => 60,
            ],
        ]], $this->statements());
        self::assertSame([[1, 'A', 50], [2, 'B', 60], [3, 'c', 7]], $this->items());
        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    public function updateOfOneColumnLeavesTheOthers(): void
    {
        $this->seed();

        $this->bulk->update([new ItemFixture(1, 'ignored', 99), new ItemFixture(3, 'ignored', 77)], ['stock'], chunkSize: 1);

        self::assertCount(2, $this->statements());
        self::assertSame([[1, 'a', 99], [2, 'b', 6], [3, 'c', 77]], $this->items());
    }

    #[Test]
    public function deleteRemovesTheRowsByKeyInChunks(): void
    {
        $this->seed();

        $deleted = $this->bulk->delete([new ItemFixture(1, 'a'), new ItemFixture(3, 'c'), new ItemFixture(2, 'b')], chunkSize: 2);

        self::assertSame(3, $deleted);
        self::assertSame([
            ['DELETE FROM items WHERE id IN (:id_0, :id_1)', ['id_0' => 1, 'id_1' => 3]],
            ['DELETE FROM items WHERE id IN (:id_0)', ['id_0' => 2]],
        ], $this->statements());
        self::assertSame([], $this->items());
        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    public function upsertInsertsNewRowsAndUpdatesEveryColumnButTheKeyOnConflict(): void
    {
        $this->seed();

        $written = $this->bulk->upsert([new ItemFixture(1, 'A', 50), new ItemFixture(4, 'd', 8)], ['id']);

        self::assertSame(2, $written);
        self::assertSame([[
            'INSERT INTO items (id, name, stock) VALUES (:r0_id, :r0_name, :r0_stock), (:r1_id, :r1_name, :r1_stock) '
            . 'ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name, stock = EXCLUDED.stock',
            ['r0_id' => 1, 'r0_name' => 'A', 'r0_stock' => 50, 'r1_id' => 4, 'r1_name' => 'd', 'r1_stock' => 8],
        ]], $this->statements());
        self::assertSame([[1, 'A', 50], [2, 'b', 6], [3, 'c', 7], [4, 'd', 8]], $this->items());
        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    public function insertAndUpsertWriteTheColumnsOfEmbeddedObjects(): void
    {
        $this->connection->execute('CREATE TABLE listings (id INTEGER PRIMARY KEY, title TEXT NOT NULL, price_amount INTEGER NOT NULL, price_currency TEXT NOT NULL, sale_amount INTEGER NULL, sale_currency TEXT NULL)');
        $this->log->reset();

        $this->bulk->insert([new ListingFixture(1, 'Lamp', new PriceFixture(1999, 'BRL'))]);
        $this->bulk->upsert([new ListingFixture(1, 'Lamp', new PriceFixture(2499, 'BRL'), new PriceFixture(1500, 'BRL'))], conflictColumns: ['id']);

        [$insert, $upsert] = $this->statements();
        self::assertSame('INSERT INTO listings (id, title, price_amount, price_currency, sale_amount, sale_currency) VALUES (:r0_id, :r0_title, :r0_price_amount, :r0_price_currency, :r0_sale_amount, :r0_sale_currency)', $insert[0]);
        self::assertStringEndsWith(
            'ON CONFLICT (id) DO UPDATE SET title = EXCLUDED.title, price_amount = EXCLUDED.price_amount, price_currency = EXCLUDED.price_currency, sale_amount = EXCLUDED.sale_amount, sale_currency = EXCLUDED.sale_currency',
            $upsert[0],
        );
        self::assertSame(
            [['id' => 1, 'title' => 'Lamp', 'price_amount' => 2499, 'price_currency' => 'BRL', 'sale_amount' => 1500, 'sale_currency' => 'BRL']],
            $this->connection->fetchAll('SELECT * FROM listings'),
        );
    }

    #[Test]
    public function upsertUpdatesOnlyTheNamedColumns(): void
    {
        $this->seed();

        $this->bulk->upsert([new ItemFixture(2, 'B', 60), new ItemFixture(3, 'C', 70)], ['id'], ['stock'], chunkSize: 1);

        self::assertCount(2, $this->statements());
        self::assertSame([[1, 'a', 5], [2, 'b', 60], [3, 'c', 70]], $this->items());
    }

    #[Test]
    public function aFailingChunkRollsBackTheEarlierOnes(): void
    {
        $this->seed();

        $error = null;
        try {
            $this->bulk->insert([new ItemFixture(10, 'new', 1), new ItemFixture(1, 'duplicate', 1)], chunkSize: 1);
        } catch (QueryException $e) {
            $error = $e;
        }

        self::assertNotNull($error);
        self::assertFalse($this->connection->inTransaction());
        self::assertSame([[1, 'a', 5], [2, 'b', 6], [3, 'c', 7]], $this->items());
    }

    #[Test]
    public function compositeKeysAreRefusedByUpdateAndDelete(): void
    {
        $line = new StockLineFixture('north', 'SKU-1', 3);

        foreach (['update' => fn(): int => $this->bulk->update([$line], ['quantity']), 'delete' => fn(): int => $this->bulk->delete([$line])] as $operation => $call) {
            try {
                $call();
                self::fail("{$operation}() accepted a composite key");
            } catch (QueryDefinitionException $e) {
                self::assertSame(5228, $e->getCode(), $operation);
            }
        }
    }

    #[Test]
    public function anUnknownPropertyIsRefusedBeforeAnyStatement(): void
    {
        try {
            $this->bulk->update([new ItemFixture(1, 'a')], ['name', 'colour']);
            self::fail('an unknown property was accepted');
        } catch (QueryDefinitionException $e) {
            self::assertSame(5225, $e->getCode());
        }
        self::assertSame([], $this->statements());
        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    public function nothingToWriteIsRefusedOrIgnored(): void
    {
        self::assertSame(0, $this->bulk->update([new ItemFixture(1, 'a')], []));
        self::assertSame(0, $this->bulk->upsert([], ['id']));

        $refusals = [
            [5226, fn(): int => $this->bulk->upsert([new ItemFixture(1, 'a')], [])],
            [5224, fn(): int => $this->bulk->insert([new CounterFixture()])],
            [5224, fn(): int => $this->bulk->upsert([new CounterFixture()], ['id'])],
        ];
        foreach ($refusals as [$code, $call]) {
            try {
                $call();
                self::fail("expected {$code}");
            } catch (QueryDefinitionException $e) {
                self::assertSame($code, $e->getCode());
            }
        }
        self::assertSame([], $this->statements());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aWriteThatWouldSkipARuleOfTheSessionIsRefused(): void
    {
        $refusals = [
            [UnsafeQueryRule::BulkOnVersionedEntity, fn(): int => $this->bulk->update([new PostFixture('t', 's')], ['title'])],
            [UnsafeQueryRule::BulkOnVersionedEntity, fn(): int => $this->bulk->delete([new CountryViewFixture(1, 'Brazil')])],
            [UnsafeQueryRule::BulkOnMixedEntities, fn(): int => $this->bulk->insert([new ItemFixture(1, 'a'), new CounterFixture()])],
            [UnsafeQueryRule::UpsertColumns, fn(): int => $this->bulk->upsert([new ItemFixture(1, 'a')], ['id'], ['id'])],
            [UnsafeQueryRule::UpsertColumns, fn(): int => $this->bulk->upsert([new ItemFixture(1, 'a')], ['id) DO NOTHING --'])],
        ];
        foreach ($refusals as [$rule, $call]) {
            try {
                $call();
                self::fail("{$rule->name} was not refused.");
            } catch (UnsafeQueryException $refused) {
                self::assertSame($rule, $refused->rule);
            }
        }
        self::assertSame([], $this->statements());
    }

    #[Test]
    public function aFailureKeepsTheRowsOfEveryChunk(): void
    {
        $this->seed();
        $this->connection->execute("CREATE TRIGGER keep_third BEFORE DELETE ON items WHEN OLD.id = 3 BEGIN SELECT RAISE(ABORT, 'kept'); END");
        $this->connection->execute("CREATE TRIGGER lock_third BEFORE UPDATE ON items WHEN OLD.id = 3 BEGIN SELECT RAISE(ABORT, 'locked'); END");
        $items  = [new ItemFixture(1, 'x', 1), new ItemFixture(2, 'x', 1), new ItemFixture(3, 'x', 1)];
        $writes = [
            fn(): int => $this->bulk->update($items, ['name'], 1),
            fn(): int => $this->bulk->delete($items, 1),
            fn(): int => $this->bulk->upsert($items, ['id'], ['name'], 1),
        ];
        foreach ($writes as $write) {
            try {
                $write();
                self::fail('The failure of the last chunk was swallowed.');
            } catch (QueryException) {
                self::assertFalse($this->connection->inTransaction());
            }
        }

        self::assertSame(['a', 'b', 'c'], array_column($this->connection->fetchAll('SELECT name FROM items ORDER BY id'), 'name'));
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function seed(): void
    {
        $this->connection->execute("INSERT INTO items (id, name, stock) VALUES (1, 'a', 5), (2, 'b', 6), (3, 'c', 7)");
        $this->log->reset();
    }

    /** @return list<array{string, array<int|string, mixed>}> */
    private function statements(): array
    {
        return array_map(static fn(array $query): array => [$query['sql'], $query['bindings']], $this->log->all());
    }

    /** @return list<list<mixed>> */
    private function items(): array
    {
        return array_map(
            static fn(array $row): array => array_values($row),
            $this->connection->fetchAll('SELECT id, name, stock FROM items ORDER BY id'),
        );
    }
}
