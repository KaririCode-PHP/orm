<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Behavior;

use KaririCode\ORM\Core\Behavior\AuditableBehavior;
use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Schema\Dialect\DialectResolver;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\NoteFixture;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── AuditTrailTestCase ───────────────────────────────────────────────

/** The audit table of each database takes the rows that a flush writes (SPEC-001 §3.3). */
abstract class AuditTrailTestCase extends TestCase
{
    private ?Connection $connection = null;

    abstract protected function connect(): Connection;

    protected function setUp(): void
    {
        $this->connection = $this->connect();
        $this->dropTables($this->connection);
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            $this->dropTables($this->connection);
        }
    }

    #[Test]
    public function anUpdateLeavesOneRowWithWhatChanged(): void
    {
        $connection = $this->connection;
        self::assertNotNull($connection);
        $connection->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY, body VARCHAR(100) NOT NULL)');
        foreach ((new AuditableBehavior())->createTableStatements('note_audit', DialectResolver::forDriver($connection->driverName())) as $ddl) {
            $connection->execute($ddl);
        }
        $session = SessionFactory::create($connection, new BehaviorRegistry());
        $note    = new NoteFixture(7, 'first');
        $session->persist($note);
        $session->flush();
        $note->body = 'segunda edição';
        $session->flush();

        $rows = $connection->fetchAll('SELECT entity_class, entity_id, actor_id, changes FROM note_audit');
        self::assertCount(1, $rows);
        self::assertSame([NoteFixture::class, '7', null], [$rows[0]['entity_class'], $rows[0]['entity_id'], $rows[0]['actor_id']]);
        self::assertIsString($rows[0]['changes']);
        self::assertSame(['body' => ['first', 'segunda edição']], json_decode($rows[0]['changes'], associative: true));
    }

    private function dropTables(Connection $connection): void
    {
        $connection->execute('DROP TABLE IF EXISTS note_audit');
        $connection->execute('DROP TABLE IF EXISTS notes');
    }
}
