<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Schema;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Core\Schema\EntityGenerator;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── EntityGeneratorTestCase ──────────────────────────────────────────

/**
 * A live table becomes a class, and the class maps the table: its rows are
 * read with the values the database holds, and the version and soft-delete
 * columns are written by a flush (SPEC-001 §10.2).
 */
abstract class EntityGeneratorTestCase extends TestCase
{
    protected Connection $connection;

    private string $directory = '';
    private string $namespace = '';

    abstract protected function connect(): Connection;

    /** @return list<string> the CREATE TABLE statements of eg_stock_items and eg_order_lines, in the driver's types */
    abstract protected function tables(): array;

    /** @return array<string, string> the TypeRegistry key expected of each column of eg_stock_items */
    abstract protected function types(): array;

    protected function setUp(): void
    {
        $this->connection = $this->connect();
        $this->directory  = sys_get_temp_dir() . '/orm_generator_' . bin2hex(random_bytes(4));
        $this->namespace  = 'KaririCode\\ORM\\Tests\\Generated\\E' . bin2hex(random_bytes(4));
        $this->dropTables();
        foreach ($this->tables() as $statement) {
            $this->connection->execute($statement);
        }
    }

    protected function tearDown(): void
    {
        if ($this->directory === '') {
            return;
        }
        $this->dropTables();
        $files = glob($this->directory . '/*.php');
        array_map(unlink(...), $files === false ? [] : $files);
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    #[Test]
    public function theGeneratedClassReadsTheRowsOfItsTable(): void
    {
        $this->connection->execute("INSERT INTO eg_stock_items (order_id, address_2, notes, price, weight, opens, placed_at, lock_version) VALUES (9000000000, 'Rua A', 'fragile', 12.50, 1.5, '08:30:00', '2026-01-15 09:00:00', 3)");
        $item = $this->find($this->generate('eg_stock_items'), 1);

        self::assertSame(
            ['id' => 1, 'orderId' => 9_000_000_000, 'address2' => 'Rua A', 'notes' => 'fragile', 'weight' => 1.5, 'opens' => '08:30:00', 'lockVersion' => 3, 'deletedAt' => null],
            array_diff_key(get_object_vars($item), ['price' => 0, 'placedAt' => 0]),
        );
        self::assertEquals(12.5, self::read($item, 'price'));
        self::assertIsString(self::read($item, 'price'), 'a decimal keeps its digits');
        self::assertEquals(new \DateTimeImmutable('2026-01-15 09:00:00 UTC'), self::read($item, 'placedAt'));
    }

    #[Test]
    public function itsColumnsKeepTheNamesAndTypesOfTheTable(): void
    {
        $meta = (new AttributeReader())->read($this->generate('eg_stock_items'));

        self::assertSame(
            $this->types(),
            array_column(array_map(static fn(ColumnMetadata $column): array => [$column->columnName, $column->type], [$meta->idColumn, ...$meta->columns]), 1, 0),
        );
        self::assertSame([true, false], [$meta->columnForProperty('notes')?->nullable, $meta->columnForProperty('price')?->nullable]);
        self::assertSame('identity', $meta->idColumn->idStrategy);
        self::assertSame(['lock_version', 'deleted_at'], [$meta->versionColumn, $meta->softDeleteColumn]);
    }

    #[Test]
    public function aFlushWritesItsVersionAndItsSoftDelete(): void
    {
        $this->connection->execute("INSERT INTO eg_stock_items (order_id, price, placed_at, lock_version) VALUES (7, 1, '2026-01-15 09:00:00', 3)");
        $class      = $this->generate('eg_stock_items');
        $session    = SessionFactory::create($this->connection);
        $repository = $session->getRepository($class);

        $repository->remove($repository->get(1));
        $session->flush();

        $row = $this->connection->fetchOne('SELECT lock_version, deleted_at FROM eg_stock_items');
        self::assertEquals(4, $row['lock_version'] ?? null);
        self::assertNotNull($row['deleted_at'] ?? null);
        self::assertInstanceOf(AbstractRepository::class, $repository);
        self::assertNull($repository->find(1));
        self::assertCount(1, $repository->onlyTrashed());
    }

    #[Test]
    public function aCompositeKeyIsReadByTheNamesOfItsColumns(): void
    {
        $this->connection->execute("INSERT INTO eg_order_lines VALUES (7, 2, 'A-1')");

        $line = $this->find($this->generate('eg_order_lines'), ['order_id' => 7, 'line_2' => 2]);

        self::assertSame(['orderId' => 7, 'line2' => 2, 'sku' => 'A-1'], get_object_vars($line));
    }

    #[Test]
    public function aSchemaGivesOneClassForEachTable(): void
    {
        $paths = (new EntityGenerator($this->connection))->generateSchema(namespace: $this->namespace, directory: $this->directory);

        self::assertContains("{$this->directory}/EgOrderLines.php", $paths);
        self::assertContains("{$this->directory}/EgStockItems.php", $paths);
        self::assertSame(array_map(is_file(...), $paths), array_fill(0, count($paths), true));
    }

    /** @return class-string<Entity> the class generated for the table, loaded */
    protected function generate(string $table, string $schema = 'public'): string
    {
        $path = (new EntityGenerator($this->connection))->generateEntity(table: $table, schema: $schema, namespace: $this->namespace, directory: $this->directory);
        require $path;
        $class = $this->namespace . '\\' . basename($path, '.php');
        self::assertTrue(is_subclass_of($class, Entity::class));

        return $class;
    }

    /** @param class-string<Entity> $class */
    private function find(string $class, mixed $id): Entity
    {
        return SessionFactory::create($this->connection)->getRepository($class)->get($id);
    }

    private static function read(Entity $entity, string $property): mixed
    {
        return get_object_vars($entity)[$property] ?? null;
    }

    private function dropTables(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS eg_stock_items');
        $this->connection->execute('DROP TABLE IF EXISTS eg_order_lines');
    }
}
