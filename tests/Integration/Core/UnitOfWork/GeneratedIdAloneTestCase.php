<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\DraftFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\TicketFixture;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── GeneratedIdAloneTestCase ─────────────────────────────────────────

/**
 * An entity that gives no column a value is a row all the same. Its INSERT was
 * left out, and the flush reported success. Each engine has its own statement
 * for it (SPEC-001 §4.1), so the same cases run on each.
 */
abstract class GeneratedIdAloneTestCase extends TestCase
{
    private Connection $connection;

    abstract protected function connection(): Connection;

    /** The type of a key that the database generates. */
    abstract protected function generatedKey(): string;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = $this->connection();
        foreach ([
            'DROP TABLE IF EXISTS tickets',
            'DROP TABLE IF EXISTS drafts',
            "CREATE TABLE tickets (id {$this->generatedKey()})",
            "CREATE TABLE drafts (id {$this->generatedKey()}, version INTEGER NOT NULL)",
        ] as $sql) {
            $this->connection->execute($sql);
        }
    }

    #[Test]
    public function eachGetsItsRowAndItsId(): void
    {
        $session = SessionFactory::create($this->connection);
        $tickets = [new TicketFixture(), new TicketFixture()];
        array_map($session->persist(...), $tickets);
        $session->flush();

        self::assertSame([1, 2], array_column($tickets, 'id'));
        self::assertSame([['id' => 1], ['id' => 2]], $this->connection->fetchAll('SELECT id FROM tickets ORDER BY id'));
        self::assertSame($tickets[1], $session->getRepository(TicketFixture::class)->find(2));
    }

    #[Test]
    public function aVersionIsNoReasonToLeaveItOut(): void
    {
        $session = SessionFactory::create($this->connection);
        $session->persist(new DraftFixture());
        $session->flush();

        self::assertSame([['id' => 1, 'version' => 0]], $this->connection->fetchAll('SELECT id, version FROM drafts'));
    }
}
