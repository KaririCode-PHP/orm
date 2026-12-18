<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Schema;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Migration\Migration;
use KaririCode\ORM\Core\Migration\MigrationGenerator;
use KaririCode\ORM\Core\Schema\Dialect\DialectResolver;
use KaririCode\ORM\Core\Schema\SchemaComparator;
use KaririCode\ORM\Tests\Integration\Core\Schema\Fixture\AddressFixture;
use KaririCode\ORM\Tests\Integration\Core\Schema\Fixture\WarehouseFixture;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── SchemaRoundTripTestCase ──────────────────────────────────────────

/**
 * The mapping becomes a schema and back: SchemaComparator finds the table
 * missing, MigrationGenerator writes it in the database's DDL, up() creates
 * it, a second comparison finds nothing to do, the ORM writes and reads a
 * row, and down() drops it again (SPEC-001 §10).
 */
abstract class SchemaRoundTripTestCase extends TestCase
{
    protected Connection $connection;
    protected Dialect    $dialect;

    private string $directory = '';

    abstract protected function connect(): Connection;

    protected function setUp(): void
    {
        $this->connection = $this->connect();
        $this->dialect    = DialectResolver::forDriver($this->connection->driverName());
        $this->connection->execute('DROP TABLE IF EXISTS warehouses');
        $this->directory = sys_get_temp_dir() . '/orm_round_trip_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if ($this->directory !== '' && is_dir($this->directory)) {
            foreach (new \GlobIterator($this->directory . '/*.php') as $file) {
                unlink((string) $file);
            }
            rmdir($this->directory);
        }
    }

    #[Test]
    public function theMappingBecomesASchemaThatMatchesIt(): void
    {
        $metadata = new MetadataRegistry(new AttributeReader());
        $meta     = $metadata->get(WarehouseFixture::class);

        $diff = (new SchemaComparator($this->connection, $metadata))->diffEntity($meta);
        self::assertTrue($diff->isNew);
        self::assertSame(['id'], $diff->primaryKey);
        self::assertSame('id', $diff->identityColumn);
        self::assertSame(
            ['id', 'deleted_at', 'code', 'city', 'version', 'address_street', 'address_zip'],
            array_map(static fn($change): string => $change->columnName, $diff->columnChanges),
        );
        self::assertCount(2, $diff->indexesToAdd);

        $migration = $this->load((new MigrationGenerator(dialect: $this->dialect))->generate([$diff], $this->directory, $this->namespace()));
        $migration->up($this->connection);

        self::assertTrue((new SchemaComparator($this->connection, $metadata))->diffEntity($meta)->isEmpty(), 'nothing left to change');

        $session   = SessionFactory::create($this->connection);
        $warehouse = new WarehouseFixture('W-1', 'Recife');
        $warehouse->address = new AddressFixture('Rua da Aurora, 1');
        $session->persist($warehouse);
        $session->flush();

        $reread = SessionFactory::create($this->connection)->getRepository(WarehouseFixture::class)->find($warehouse->id);
        self::assertEquals(new AddressFixture('Rua da Aurora, 1'), $reread?->address);

        $migration->down($this->connection);
        self::assertTrue((new SchemaComparator($this->connection, $metadata))->diffEntity($meta)->isNew, 'down() dropped the table');
    }

    private function namespace(): string
    {
        return 'KaririCode\\ORM\\Tests\\Generated\\R' . bin2hex(random_bytes(4));
    }

    private function load(string $path): Migration
    {
        require $path;
        $class = $this->namespaceOf($path) . '\\' . basename($path, '.php');
        $migration = new $class();
        self::assertInstanceOf(Migration::class, $migration);

        return $migration;
    }

    private function namespaceOf(string $path): string
    {
        preg_match('/^namespace (.+);$/m', (string) file_get_contents($path), $match);

        return $match[1] ?? '';
    }
}
