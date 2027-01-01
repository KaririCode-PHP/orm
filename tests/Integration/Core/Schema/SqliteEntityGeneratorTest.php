<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Schema;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Schema\EntityGenerator;
use KaririCode\ORM\Exception\EntityFileNotWrittenException;
use KaririCode\ORM\Exception\TableNotIntrospectableException;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/** Entity stubs of a SQLite database, which keeps the type names as the DDL wrote them. */
final class SqliteEntityGeneratorTest extends EntityGeneratorTestCase
{
    protected function connect(): Connection
    {
        return Databases::sqlite();
    }

    protected function tables(): array
    {
        return [
            'CREATE TABLE eg_stock_items (id INTEGER PRIMARY KEY, order_id BIGINT NOT NULL, address_2 VARCHAR(40), notes TEXT, price DECIMAL(10,2) NOT NULL, weight DOUBLE, opens TIME, placed_at DATETIME NOT NULL, lock_version INTEGER NOT NULL DEFAULT 0, deleted_at DATETIME)',
            'CREATE TABLE eg_order_lines (order_id INTEGER NOT NULL, line_2 INTEGER NOT NULL, sku VARCHAR(20), PRIMARY KEY (order_id, line_2))',
        ];
    }

    protected function types(): array
    {
        return ['id' => 'int', 'order_id' => 'bigint', 'address_2' => 'string', 'notes' => 'text', 'price' => 'decimal', 'weight' => 'float', 'opens' => 'string', 'placed_at' => 'datetime_immutable', 'deleted_at' => 'datetime_immutable', 'lock_version' => 'int'];
    }

    #[Test]
    #[TestWith(['BOOLEAN', 'bool', 'bool'])]
    #[TestWith(['SMALLINT', 'int', 'smallint'])]
    #[TestWith(['MEDIUMINT UNSIGNED', 'int', 'int'])]
    #[TestWith(['REAL', 'float', 'float'])]
    #[TestWith(['NUMERIC', 'string', 'decimal'])]
    #[TestWith(['DATE', 'DateTimeImmutable', 'datetime_immutable'])]
    #[TestWith(['TIMESTAMP WITH TIME ZONE', 'DateTimeImmutable', 'datetime_immutable'])]
    #[TestWith(['TIME WITHOUT TIME ZONE', 'string', 'string'])]
    #[TestWith(['INTERVAL', 'string', 'string'])]
    #[TestWith(['POINT', 'string', 'string'])]
    #[TestWith(['DATERANGE', 'string', 'string'])]
    #[TestWith(['UUID', 'string', 'uuid'])]
    #[TestWith(['JSONB', 'array', 'json'])]
    #[TestWith(['CHAR(2)', 'string', 'string'])]
    public function aColumnTypeGivesAPropertyThatItsConverterCanFill(string $sqlType, string $phpType, string $ormType): void
    {
        $this->connection->execute("CREATE TABLE eg_typed (id INTEGER PRIMARY KEY, value {$sqlType})");
        $class = $this->generate('eg_typed');

        self::assertSame($ormType, (new AttributeReader())->read($class)->columnForProperty('value')?->type);
        self::assertSame("?{$phpType}", (string) (new \ReflectionProperty($class, 'value'))->getType());
    }

    #[Test]
    public function aVersionThatIsNotANumberIsAColumnLikeAnyOther(): void
    {
        $this->connection->execute('CREATE TABLE eg_releases (tag VARCHAR(20) PRIMARY KEY, version VARCHAR(20) NOT NULL)');
        $meta = (new AttributeReader())->read($this->generate('eg_releases'));

        self::assertFalse($meta->hasOptimisticLock());
        self::assertSame('string', $meta->columnForProperty('version')?->type);
        self::assertSame('assigned', $meta->idColumn->idStrategy);
    }

    #[Test]
    #[TestWith(['deleted_at DATETIME NOT NULL'])]
    #[TestWith(['archived_at INTEGER'])]
    public function aColumnThatCannotHoldTheStampIsNotASoftDelete(string $column): void
    {
        $this->connection->execute("CREATE TABLE eg_files (id INTEGER PRIMARY KEY, {$column})");

        self::assertFalse((new AttributeReader())->read($this->generate('eg_files'))->isSoftDeletable());
    }

    /** A name comes from the database, and it becomes code and a path. */
    #[Test]
    #[Group('fail-closed')]
    public function aHostileNameStaysAName(): void
    {
        $this->connection->execute("CREATE TABLE \"../eg'); evil('\" (id INTEGER PRIMARY KEY, \"2nd-name'\" TEXT)");
        $class = $this->generate("../eg'); evil('");
        $meta  = (new AttributeReader())->read($class);

        self::assertStringEndsWith('\\EgEvil', $class);
        self::assertSame("../eg'); evil('", $meta->table);
        self::assertSame("2nd-name'", $meta->columnForProperty('_2ndName')?->columnName);
    }

    #[Test]
    public function aTableThatDoesNotExistIsRefused(): void
    {
        $this->expectException(TableNotIntrospectableException::class);
        $this->expectExceptionMessage('public.eg_missing');
        $this->generate('eg_missing');
    }

    /** It returned the path of a file that was never written, with only a warning of PHP. */
    #[Test]
    #[Group('fail-closed')]
    public function aFileThatCannotBeWrittenIsReported(): void
    {
        $this->connection->execute('CREATE TABLE eg_parts (id INTEGER PRIMARY KEY)');

        foreach ([__FILE__, __FILE__ . '/below'] as $directory) {
            try {
                (new EntityGenerator($this->connection))->generateEntity('eg_parts', 'main', directory: $directory);
                self::fail('The path of no file was returned.');
            } catch (EntityFileNotWrittenException $refused) {
                self::assertSame(['EgParts', $directory], [$refused->className, $refused->directory]);
            }
        }

        self::assertNull(error_get_last(), 'and PHP says nothing beside it');
    }
}
