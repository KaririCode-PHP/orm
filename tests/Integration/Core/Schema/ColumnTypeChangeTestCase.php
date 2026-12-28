<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Schema;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Migration\Migration;
use KaririCode\ORM\Core\Migration\MigrationGenerator;
use KaririCode\ORM\Core\Schema\Dialect\DialectResolver;
use KaririCode\ORM\Core\Schema\SchemaComparator;
use KaririCode\ORM\Tests\Integration\Core\Schema\Fixture\SeatFixture;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ColumnTypeChangeTestCase ─────────────────────────────────────────

/** A column of another type than its property is changed with its rows in place (SPEC-001 §10). */
abstract class ColumnTypeChangeTestCase extends TestCase
{
    private ?Connection $connection = null;
    private string $directory = '';

    abstract protected function connect(): Connection;

    protected function setUp(): void
    {
        $this->connection = $this->connect();
        $this->connection->execute('DROP TABLE IF EXISTS seats');
        $this->directory = sys_get_temp_dir() . '/orm_type_change_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->connection?->execute('DROP TABLE IF EXISTS seats');
        if (is_dir($this->directory)) {
            foreach (new \GlobIterator($this->directory . '/*.php') as $file) {
                unlink((string) $file);
            }
            rmdir($this->directory);
        }
    }

    #[Test]
    public function theColumnTakesTheMappedTypeAndKeepsItsValues(): void
    {
        $connection = $this->connection;
        self::assertNotNull($connection);
        $connection->execute('CREATE TABLE seats (id INTEGER PRIMARY KEY, number SMALLINT NOT NULL)');
        $connection->execute('INSERT INTO seats VALUES (1, 12)');
        $comparator = new SchemaComparator($connection, new MetadataRegistry(new AttributeReader()));

        $diffs = $comparator->diff([SeatFixture::class]);
        self::assertCount(1, $diffs);
        self::assertFalse($diffs[0]->isNew);
        self::assertSame(['number'], array_map(static fn($change): string => $change->columnName, $diffs[0]->columnChanges));

        $migration = $this->load((new MigrationGenerator(dialect: DialectResolver::forDriver($connection->driverName())))->generate($diffs, $this->directory, 'KaririCode\\ORM\\Tests\\Generated\\T' . bin2hex(random_bytes(4))));
        $migration->up($connection);
        self::assertSame([], $comparator->diff([SeatFixture::class]));
        $connection->execute('INSERT INTO seats VALUES (2, 70000)');

        // The type that information_schema gives has no length, so down() does not guess the old one
        $migration->down($connection);
        self::assertSame([['id' => 1, 'number' => 12], ['id' => 2, 'number' => 70000]], $connection->fetchAll('SELECT id, number FROM seats ORDER BY id'));
    }

    private function load(string $path): Migration
    {
        require $path;
        preg_match('/^namespace (.+);$/m', (string) file_get_contents($path), $match);
        $class     = ($match[1] ?? '') . '\\' . basename($path, '.php');
        $migration = new $class();
        self::assertInstanceOf(Migration::class, $migration);

        return $migration;
    }
}
