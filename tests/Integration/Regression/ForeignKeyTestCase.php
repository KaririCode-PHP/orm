<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Behavior\AuditableBehavior;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Mapping\MorphMap;
use KaririCode\ORM\Core\Schema\Dialect\SqliteDialect;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\PhotoFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\VideoFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\TestCase;

// ── ForeignKeyTestCase ───────────────────────────────────────────────

/** Rows that refer to each other through each kind of relation, and a session over them. */
abstract class ForeignKeyTestCase extends TestCase
{
    protected InMemoryQueryLogger $queries;
    protected Connection          $connection;
    protected Session             $session;

    #[\Override]
    protected function setUp(): void
    {
        $this->queries    = new InMemoryQueryLogger();
        $this->connection = Databases::sqlite($this->queries);
        foreach ([
            'PRAGMA foreign_keys = ON',
            "CREATE TABLE carts (id INTEGER PRIMARY KEY, owner TEXT NOT NULL CHECK (owner <> 'refused'))",
            'CREATE TABLE coupons (id INTEGER PRIMARY KEY, code TEXT NOT NULL)',
            'CREATE TABLE cart_lines (id INTEGER PRIMARY KEY, cart_id INTEGER NULL REFERENCES carts (id) ON DELETE CASCADE, coupon_id INTEGER NULL REFERENCES coupons (id), sku TEXT NOT NULL)',
            'CREATE TABLE depots (id INTEGER PRIMARY KEY, city TEXT NOT NULL)',
            'CREATE TABLE parcels (id INTEGER PRIMARY KEY, depot_id INTEGER NOT NULL REFERENCES depots (id), label TEXT NOT NULL)',
            'CREATE TABLE photos (id INTEGER PRIMARY KEY, title TEXT NOT NULL)',
            'CREATE TABLE videos (id INTEGER PRIMARY KEY, title TEXT NOT NULL)',
            'CREATE TABLE remarks (id INTEGER PRIMARY KEY, remarkable_type TEXT NULL, remarkable_id INTEGER NULL, body TEXT NOT NULL)',
            'CREATE TABLE albums (id INTEGER PRIMARY KEY, title TEXT NOT NULL)',
            'CREATE TABLE sponsors (id TEXT PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE students (id INTEGER PRIMARY KEY, sponsor_id TEXT NULL REFERENCES sponsors (id) ON DELETE SET NULL, name TEXT NOT NULL)',
            'CREATE TABLE lockers (id INTEGER PRIMARY KEY, student_id INTEGER NULL REFERENCES students (id), label TEXT NOT NULL)',
            'CREATE TABLE courses (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE enrollments (id INTEGER PRIMARY KEY, student_id INTEGER NULL REFERENCES students (id), course_id INTEGER NULL REFERENCES courses (id), version INTEGER NOT NULL, updated_at TEXT NULL, term TEXT NOT NULL)',
            'CREATE TABLE nodes (id INTEGER PRIMARY KEY, parent_id INTEGER NULL REFERENCES nodes (id), name TEXT NOT NULL)',
            'CREATE TABLE countries (id INTEGER PRIMARY KEY, code INTEGER NOT NULL UNIQUE, name TEXT NOT NULL)',
            'CREATE TABLE addresses (id INTEGER PRIMARY KEY, country_code INTEGER NULL REFERENCES countries (code), street TEXT NOT NULL)',
            'CREATE TABLE magazines (id INTEGER PRIMARY KEY, publisher_id INTEGER NULL, title TEXT NOT NULL)',
            'CREATE TABLE issues (id INTEGER PRIMARY KEY, magazine_id INTEGER NOT NULL REFERENCES magazines (id), number INTEGER NOT NULL)',
            'CREATE TABLE shelves (id INTEGER PRIMARY KEY, room TEXT NOT NULL)',
            'CREATE TABLE readers (id INTEGER PRIMARY KEY, name TEXT NOT NULL, deleted_at TEXT NULL)',
            'CREATE TABLE volumes (id INTEGER PRIMARY KEY, shelf_id INTEGER NULL REFERENCES shelves (id) ON DELETE SET NULL, reader_id INTEGER NULL REFERENCES readers (id), version INTEGER NOT NULL, title TEXT NOT NULL)',
            'CREATE TABLE slots (shelf_id INTEGER NOT NULL, position INTEGER NOT NULL, deleted_at TEXT NULL, PRIMARY KEY (shelf_id, position))',
            'CREATE TABLE loans (id INTEGER PRIMARY KEY, volume_id INTEGER NULL REFERENCES volumes (id), due TEXT NOT NULL)',
            'CREATE TABLE labels (id TEXT PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE logbooks (id INTEGER PRIMARY KEY, deleted_at TEXT NULL)',
            'CREATE TABLE log_entries (id INTEGER PRIMARY KEY, logbook_id INTEGER NOT NULL, body TEXT NOT NULL, version INTEGER NOT NULL, deleted_at TEXT NULL)',
            ...(new AuditableBehavior())->createTableStatements('enrollment_audit', new SqliteDialect()),
            "INSERT INTO carts VALUES (1, 'ana'), (2, 'bia'), (3, 'caio')",
            "INSERT INTO coupons VALUES (1, 'TEN')",
            "INSERT INTO cart_lines VALUES (10, 1, NULL, 'A'), (20, 2, NULL, 'B'), (30, NULL, NULL, 'C'), (40, 3, 1, 'D')",
            "INSERT INTO depots VALUES (1, 'Crato')",
            "INSERT INTO parcels VALUES (10, 1, 'books')",
            "INSERT INTO photos VALUES (1, 'sea'), (2, 'sky')",
            "INSERT INTO videos VALUES (1, 'rain'), (2, 'wind')",
            "INSERT INTO remarks VALUES (1, 'video', 2, 'loud'), (2, 'photo', 1, 'blue')",
            "INSERT INTO students VALUES (1, NULL, 'ana'), (2, NULL, 'bia')",
            "INSERT INTO lockers VALUES (1, 1, 'L1')",
            "INSERT INTO courses VALUES (1, 'php'), (2, 'sql')",
            "INSERT INTO enrollments VALUES (1, 1, 1, 0, NULL, '2026')",
            "INSERT INTO nodes VALUES (1, NULL, 'root'), (2, 1, 'leaf'), (3, 3, 'itself')",
            "INSERT INTO countries VALUES (1, 55, 'Brasil'), (2, 351, 'Portugal')",
            "INSERT INTO addresses VALUES (1, 55, 'Rua da Praia')",
            "INSERT INTO magazines VALUES (1, NULL, 'Cariri'), (2, NULL, 'Sertao')",
            'INSERT INTO issues VALUES (1, 1, 12)',
            "INSERT INTO shelves VALUES (1, 'north'), (2, 'south')",
            "INSERT INTO readers VALUES (1, 'ana', NULL)",
            "INSERT INTO volumes VALUES (10, 1, NULL, 3, 'A'), (20, 1, 1, 0, 'B'), (30, 2, 1, 0, 'C')",
            'INSERT INTO slots VALUES (1, 1, NULL), (1, 2, NULL)',
            "INSERT INTO loans VALUES (1, NULL, '2027-02-01')",
            'INSERT INTO logbooks VALUES (1, NULL), (2, NULL)',
            "INSERT INTO log_entries VALUES (1, 1, 'first', 0, NULL), (2, 1, 'second', 0, NULL)",
        ] as $sql) {
            $this->connection->execute($sql);
        }
        $this->session = SessionFactory::create($this->connection, morphs: new MorphMap(['photo' => PhotoFixture::class, 'video' => VideoFixture::class]));
    }

    /** One flush, which leaves the next one nothing to write. */
    protected function flushOnce(): void
    {
        $this->session->flush();
        $this->queries->reset();
        $this->session->flush();

        self::assertSame([], $this->writes(), 'the first flush wrote everything');
    }

    /** @return list<string> the statements since the last reset of the log that are not reads */
    protected function writes(): array
    {
        return array_values(array_filter(array_column($this->queries->all(), 'sql'), static fn(string $sql): bool => !str_starts_with($sql, 'SELECT')));
    }

    protected function cart(int $id): CartFixture
    {
        return $this->found(CartFixture::class, $id);
    }

    protected function line(int $id): CartLineFixture
    {
        return $this->found(CartLineFixture::class, $id);
    }

    /**
     * @template T of Entity
     * @param class-string<T> $class
     * @return T
     */
    protected function found(string $class, int $id): Entity
    {
        $entity = $this->session->getRepository($class)->find($id);
        self::assertInstanceOf($class, $entity);

        return $entity;
    }

    protected function cartOf(int $line): mixed
    {
        return $this->row('cart_lines', $line)['cart_id'];
    }

    /** @return list<mixed> the ids that the table has, in order */
    protected function ids(string $table): array
    {
        return array_column($this->connection->fetchAll("SELECT id FROM {$table} ORDER BY id"), 'id');
    }

    /** @return array<string, mixed> */
    protected function row(string $table, int $id): array
    {
        $row = $this->connection->fetchOne("SELECT * FROM {$table} WHERE id = :id", ['id' => $id]);
        self::assertNotNull($row, "{$table} has no row {$id}");

        return $row;
    }
}
