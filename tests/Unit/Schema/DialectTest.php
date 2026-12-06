<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Schema;

use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Schema\Dialect\DialectResolver;
use KaririCode\ORM\Schema\Dialect\MySqlDialect;
use KaririCode\ORM\Schema\Dialect\PostgreSqlDialect;
use KaririCode\ORM\Schema\Dialect\SqliteDialect;
use PHPUnit\Framework\Attributes\DataProvider;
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
    public function testColumnTypesAndDefaults(Dialect $dialect, array $expected): void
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
    public function testTypeRegistryKeysMapToTheirColumnTypes(Dialect $dialect, array $expected): void
    {
        self::assertSame($expected, array_map($dialect->mapType(...), array_combine(array_keys($expected), array_keys($expected))));
    }

    /** @param array{driver: string, types: array<string, string>, varchar100: string, int100: string, uuid: ?string, json: string, timestamp: string, ignore: string, update: string, identifier: string, quoted: string, matches: list<array{string, string}>, differs: list<array{string, string}>} $expected */
    #[DataProvider('dialects')]
    public function testUpsertClausesAndQuoting(Dialect $dialect, array $expected): void
    {
        self::assertSame($expected['ignore'], $dialect->upsertIgnoreClause('event_id'));
        self::assertSame($expected['update'], $dialect->upsertUpdateClause(['id', 'sku'], ['name', 'stock']));
        self::assertSame($expected['quoted'], $dialect->quoteIdentifier($expected['identifier']));
    }

    public function testTheNextSequenceValueIsBoundOnPostgreSqlAndQuotedOnMySql(): void
    {
        $pgsql = (new PostgreSqlDialect())->nextSequenceValueSql('billing.ledgers_id_seq');
        self::assertSame('SELECT nextval(:sequence) AS id', $pgsql->sql);
        self::assertSame(['sequence' => 'billing.ledgers_id_seq'], $pgsql->bindings);

        $mysql = (new MySqlDialect())->nextSequenceValueSql('billing.odd`name');
        self::assertSame('SELECT NEXTVAL(`billing`.`odd``name`) AS id', $mysql->sql);
        self::assertSame([], $mysql->bindings);

        self::assertNull((new SqliteDialect())->nextSequenceValueSql('ledgers_id_seq'), 'SQLite has no sequences');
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
    public function testTheResolverPicksTheDialectOfTheDriver(string $driver, string $dialect): void
    {
        self::assertInstanceOf($dialect, DialectResolver::forDriver($driver));
    }

    /** @param array{driver: string, types: array<string, string>, varchar100: string, int100: string, uuid: ?string, json: string, timestamp: string, ignore: string, update: string, identifier: string, quoted: string, matches: list<array{string, string}>, differs: list<array{string, string}>} $expected */
    #[DataProvider('dialects')]
    public function testLiveAndMappedTypesAreComparedByMeaning(Dialect $dialect, array $expected): void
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
