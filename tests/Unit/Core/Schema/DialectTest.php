<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Schema;

use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Core\Mapping\IndexMetadata;
use KaririCode\ORM\Core\Schema\Dialect\DialectResolver;
use KaririCode\ORM\Core\Schema\Dialect\MySqlDialect;
use KaririCode\ORM\Core\Schema\Dialect\PostgreSqlDialect;
use KaririCode\ORM\Core\Schema\Dialect\SqliteDialect;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── DialectTest ──────────────────────────────────────────────────────

/** What each dialect writes for the schema tools, the outbox and bulk upserts. */
final class DialectTest extends TestCase
{
    /** @return iterable<string, array{Dialect, array{driver: string, types: array<string, string>, varchar100: string, int100: string, uuid: ?string, json: string, timestamp: string, ignore: string, update: string, identifier: string, quoted: string, matches: list<array{string, string}>, differs: list<array{string, string}>}}> */
    public static function dialects(): iterable
    {
        yield 'pgsql' => [new PostgreSqlDialect(), [
            'driver'     => 'pgsql',
            'types'      => ['string' => 'VARCHAR(255)', 'int' => 'INTEGER', 'json' => 'JSONB', 'unknown' => 'TEXT'],
            'varchar100' => 'VARCHAR(100)',
            'int100'     => 'INTEGER',
            'uuid'       => 'gen_random_uuid()',
            'json'       => 'JSONB',
            'timestamp'  => 'TIMESTAMPTZ',
            'ignore'     => 'ON CONFLICT (event_id) DO NOTHING',
            'update'     => 'ON CONFLICT (id, sku) DO UPDATE SET name = EXCLUDED.name, stock = EXCLUDED.stock',
            'identifier' => 'odd"name',
            'quoted'     => '"odd""name"',
            'matches'    => [['int4', 'INTEGER'], ['character varying(80)', 'VARCHAR(255)'], [' timestamp with time zone ', 'TIMESTAMPTZ']],
            'differs'    => [['text', 'INTEGER'], ['jsonb', 'UUID']],
        ]];
        yield 'mysql' => [new MySqlDialect(), [
            'driver'     => 'mysql',
            'types'      => ['string' => 'VARCHAR(255)', 'int' => 'INT', 'json' => 'JSON', 'unknown' => 'TEXT'],
            'varchar100' => 'VARCHAR(100)',
            'int100'     => 'INT',
            'uuid'       => null,
            'json'       => 'JSON',
            'timestamp'  => 'DATETIME(6)',
            'ignore'     => 'ON DUPLICATE KEY UPDATE event_id = event_id',
            'update'     => 'ON DUPLICATE KEY UPDATE name = VALUES(name), stock = VALUES(stock)',
            'identifier' => 'odd`name',
            'quoted'     => '`odd``name`',
            'matches'    => [['int', 'INTEGER'], ['double', 'DOUBLE PRECISION'], ['varchar(40)', 'VARCHAR(255)']],
            'differs'    => [['text', 'INT'], ['json', 'CHAR(36)']],
        ]];
        yield 'sqlite' => [new SqliteDialect(), [
            'driver'     => 'sqlite',
            'types'      => ['string' => 'TEXT', 'int' => 'INTEGER', 'json' => 'TEXT', 'unknown' => 'TEXT'],
            'varchar100' => 'TEXT',
            'int100'     => 'INTEGER',
            'uuid'       => null,
            'json'       => 'TEXT',
            'timestamp'  => 'TEXT',
            'ignore'     => 'ON CONFLICT (event_id) DO NOTHING',
            'update'     => 'ON CONFLICT (id, sku) DO UPDATE SET name = EXCLUDED.name, stock = EXCLUDED.stock',
            'identifier' => 'odd"name',
            'quoted'     => '"odd""name"',
            'matches'    => [['varchar(10)', 'TEXT'], ['boolean', 'INTEGER'], ['float', 'REAL']],
            'differs'    => [['integer', 'TEXT'], ['real', 'INTEGER']],
        ]];
    }

    /** @param array{driver: string, types: array<string, string>, varchar100: string, int100: string, uuid: ?string, json: string, timestamp: string, ignore: string, update: string, identifier: string, quoted: string, matches: list<array{string, string}>, differs: list<array{string, string}>} $expected */
    #[DataProvider('dialects')]
    #[Test]
    public function columnTypesAndDefaults(Dialect $dialect, array $expected): void
    {
        self::assertSame($expected['driver'], $dialect->driverName());
        self::assertSame($expected['types'], array_map($dialect->mapType(...), [
            'string'  => 'string',
            'int'     => 'int',
            'json'    => 'json',
            'unknown' => 'SomeValueObject',
        ]));
        self::assertSame($expected['varchar100'], $dialect->mapType('string', 100));
        self::assertSame($expected['int100'], $dialect->mapType('int', 100));
        self::assertSame($expected['uuid'], $dialect->uuidDefault());
        self::assertSame($expected['json'], $dialect->jsonColumnType());
        self::assertSame($expected['timestamp'], $dialect->timestampColumnType());
    }

    /** @return iterable<string, array{Dialect, array<string, string>}> */
    public static function registryKeys(): iterable
    {
        yield 'PostgreSQL' => [new PostgreSqlDialect(), ['datetime_immutable' => 'TIMESTAMPTZ', 'bigint' => 'BIGINT', 'boolean' => 'BOOLEAN', 'jsonb' => 'JSONB', 'numeric' => 'NUMERIC(18,4)']];
        yield 'MySQL'      => [new MySqlDialect(), ['datetime_immutable' => 'DATETIME(6)', 'bigint' => 'BIGINT', 'boolean' => 'TINYINT(1)', 'jsonb' => 'JSON', 'numeric' => 'DECIMAL(18,4)']];
        yield 'SQLite'     => [new SqliteDialect(), ['datetime_immutable' => 'TEXT', 'bigint' => 'INTEGER', 'boolean' => 'INTEGER', 'jsonb' => 'TEXT', 'numeric' => 'NUMERIC']];
    }

    /**
     * The keys #[Column] and PropertyTypeResolver give (a DateTimeImmutable
     * property is 'datetime_immutable') map to real column types, not TEXT:
     * a TEXT mapping makes SchemaComparator propose ALTER COLUMN … TYPE TEXT.
     *
     * @param array<string, string> $expected
     */
    #[DataProvider('registryKeys')]
    #[Test]
    public function typeRegistryKeysMapToTheirColumnTypes(Dialect $dialect, array $expected): void
    {
        self::assertSame($expected, array_map($dialect->mapType(...), array_combine(array_keys($expected), array_keys($expected))));
    }

    /** @param array{driver: string, types: array<string, string>, varchar100: string, int100: string, uuid: ?string, json: string, timestamp: string, ignore: string, update: string, identifier: string, quoted: string, matches: list<array{string, string}>, differs: list<array{string, string}>} $expected */
    #[DataProvider('dialects')]
    #[Test]
    public function upsertClausesAndQuoting(Dialect $dialect, array $expected): void
    {
        self::assertSame($expected['ignore'], $dialect->upsertIgnoreClause('event_id'));
        self::assertSame($expected['update'], $dialect->upsertUpdateClause(['id', 'sku'], ['name', 'stock']));
        self::assertSame($expected['quoted'], $dialect->quoteIdentifier($expected['identifier']));
    }

    #[Test]
    public function theNextSequenceValueIsBoundOnPostgreSqlAndQuotedOnMySql(): void
    {
        $pgsql = (new PostgreSqlDialect())->nextSequenceValueSql('billing.ledgers_id_seq');
        self::assertSame('SELECT nextval(:sequence) AS id', $pgsql->sql);
        self::assertSame(['sequence' => 'billing.ledgers_id_seq'], $pgsql->bindings);

        $mysql = (new MySqlDialect())->nextSequenceValueSql('billing.odd`name');
        self::assertSame('SELECT NEXTVAL(`billing`.`odd``name`) AS id', $mysql->sql);
        self::assertSame([], $mysql->bindings);

        self::assertNull((new SqliteDialect())->nextSequenceValueSql('ledgers_id_seq'), 'SQLite has no sequences');
    }

    #[Test]
    public function indexDdlFollowsEachDatabase(): void
    {
        $pgsql = new PostgreSqlDialect();
        self::assertSame('CREATE INDEX n ON t USING gin (a)', $pgsql->createIndexSql('t', new IndexMetadata(name: 'n', columns: ['a'], unique: false, type: 'GIN')));
        self::assertSame('CREATE UNIQUE INDEX n ON t (a, b)', $pgsql->createIndexSql('t', new IndexMetadata(name: 'n', columns: ['a', 'b'], unique: true, type: 'btree')));
        self::assertSame('DROP INDEX IF EXISTS billing.n', $pgsql->dropIndexSql('billing.orders', 'n'), 'an index lives in its table\'s schema');
        self::assertSame('DROP INDEX IF EXISTS n', $pgsql->dropIndexSql('orders', 'n'));

        $mysql = new MySqlDialect();
        self::assertSame('CREATE INDEX n ON t (a) USING HASH', $mysql->createIndexSql('t', new IndexMetadata(name: 'n', columns: ['a'], unique: false, type: 'hash')));
        self::assertSame('CREATE UNIQUE INDEX n ON t (a)', $mysql->createIndexSql('t', new IndexMetadata(name: 'n', columns: ['a'], unique: true, type: 'gin')), 'a method MySQL lacks falls back to its B-tree');
        self::assertSame('DROP INDEX n ON t', $mysql->dropIndexSql('t', 'n'));

        $sqlite = new SqliteDialect();
        self::assertSame('CREATE UNIQUE INDEX n ON t (a)', $sqlite->createIndexSql('t', new IndexMetadata(name: 'n', columns: ['a'], unique: true, type: 'hash')));
        self::assertSame('DROP INDEX IF EXISTS n', $sqlite->dropIndexSql('t', 'n'));
    }

    #[Test]
    public function columnAndSequenceDdlFollowsEachDatabase(): void
    {
        $pgsql = new PostgreSqlDialect();
        self::assertSame('id BIGINT GENERATED BY DEFAULT AS IDENTITY', $pgsql->identityColumnSql('id', 'BIGINT'));
        self::assertSame('ALTER TABLE t DROP COLUMN IF EXISTS c', $pgsql->dropColumnSql('t', 'c'));
        self::assertSame('ALTER TABLE t ALTER COLUMN c TYPE TEXT', $pgsql->alterColumnTypeSql(table: 't', column: 'c', type: 'TEXT', nullable: true));

        $mysql = new MySqlDialect();
        self::assertSame('id BIGINT NOT NULL AUTO_INCREMENT', $mysql->identityColumnSql('id', 'BIGINT'));
        self::assertSame('ALTER TABLE t MODIFY COLUMN c TEXT NULL', $mysql->alterColumnTypeSql(table: 't', column: 'c', type: 'TEXT', nullable: true));
        self::assertSame('CREATE SEQUENCE IF NOT EXISTS s INCREMENT BY 3', $mysql->createSequenceSql('s', 3));
        self::assertSame('DROP SEQUENCE IF EXISTS s', $mysql->dropSequenceSql('s'));

        $sqlite = new SqliteDialect();
        self::assertSame('id INTEGER PRIMARY KEY AUTOINCREMENT', $sqlite->identityColumnSql('id', 'BIGINT'));
        self::assertNull($sqlite->alterColumnTypeSql(table: 't', column: 'c', type: 'TEXT', nullable: true));
        self::assertNull($sqlite->createSequenceSql('s', 1));
        self::assertNull($sqlite->dropSequenceSql('s'));
    }

    /** @return iterable<string, array{string, class-string<Dialect>}> */
    public static function drivers(): iterable
    {
        yield 'mysql' => ['mysql', MySqlDialect::class];
        yield 'sqlite' => ['sqlite', SqliteDialect::class];
        yield 'pgsql' => ['pgsql', PostgreSqlDialect::class];
        yield 'any other' => ['sqlsrv', PostgreSqlDialect::class];
    }

    /** @param class-string<Dialect> $dialect */
    #[DataProvider('drivers')]
    #[Test]
    public function theResolverPicksTheDialectOfTheDriver(string $driver, string $dialect): void
    {
        self::assertInstanceOf($dialect, DialectResolver::forDriver($driver));
    }

    /** @param array{driver: string, types: array<string, string>, varchar100: string, int100: string, uuid: ?string, json: string, timestamp: string, ignore: string, update: string, identifier: string, quoted: string, matches: list<array{string, string}>, differs: list<array{string, string}>} $expected */
    #[DataProvider('dialects')]
    #[Test]
    public function liveAndMappedTypesAreComparedByMeaning(Dialect $dialect, array $expected): void
    {
        self::assertSame('NUMERIC', $dialect->normaliseType('  numeric(10,2) '));

        foreach ($expected['matches'] as [$live, $mapped]) {
            self::assertTrue($dialect->typesMatch($live, $mapped), "{$live} ~ {$mapped}");
        }

        foreach ($expected['differs'] as [$live, $mapped]) {
            self::assertFalse($dialect->typesMatch($live, $mapped), "{$live} !~ {$mapped}");
        }
    }
}
