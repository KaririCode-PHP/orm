<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\EntityNotSoftDeletableException;
use KaririCode\ORM\Exception\ReadOnlyException;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\CommentFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\CountryViewFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\NoteFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ReadOnlyEntityTest ───────────────────────────────────────────────

/**
 * #[Entity(readOnly: true)] is never written: staging it throws, and a
 * change made in memory to a loaded instance is not flushed (SPEC-001 §3.1).
 */
final class ReadOnlyEntityTest extends TestCase
{
    private InMemoryQueryLogger $log;
    private Connection $connection;
    private Session $session;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = Databases::sqlite($this->log);
        $this->connection->execute('CREATE TABLE countries (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $this->connection->execute("INSERT INTO countries (id, name) VALUES (1, 'Brazil')");
        $this->connection->execute('CREATE TABLE comments (id INTEGER PRIMARY KEY, body TEXT NOT NULL, deleted_at TEXT NULL)');
        $this->connection->execute("INSERT INTO comments (id, body) VALUES (5, 'first')");
        $this->session = SessionFactory::create($this->connection);
    }

    #[Test]
    public function aChangedReadOnlyEntityIsNotWritten(): void
    {
        $country = $this->session->getRepository(CountryViewFixture::class)->find(1);
        self::assertInstanceOf(CountryViewFixture::class, $country);
        $this->log->reset();

        $country->name = 'Changed in memory';
        $this->session->flush();

        self::assertSame([], $this->log->all(), 'no transaction, no UPDATE');
        self::assertSame(['name' => 'Brazil'], $this->connection->fetchOne('SELECT name FROM countries WHERE id = 1'));
    }

    #[Test]
    public function entitiesTrackedAfterAReadOnlyOneAreStillFlushed(): void
    {
        $country = $this->session->getRepository(CountryViewFixture::class)->find(1);
        $comment = $this->session->getRepository(CommentFixture::class)->find(5);
        self::assertInstanceOf(CountryViewFixture::class, $country);
        self::assertInstanceOf(CommentFixture::class, $comment);

        $country->name = 'Changed in memory';
        $comment->body = 'edited';
        $this->session->flush();

        self::assertSame(['body' => 'edited'], $this->connection->fetchOne('SELECT body FROM comments WHERE id = 5'));
        self::assertSame(['name' => 'Brazil'], $this->connection->fetchOne('SELECT name FROM countries WHERE id = 1'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function noWriteOfAReadOnlyEntityIsScheduled(): void
    {
        $country = $this->session->getRepository(CountryViewFixture::class)->get(1);
        $writes  = [
            'persist'     => fn() => $this->session->persist(new CountryViewFixture(2, 'Chile')),
            'save'        => fn() => $this->session->unitOfWork->scheduleUpdate($country),
            'remove'      => fn() => $this->session->remove($country),
            'forceDelete' => fn() => $this->session->forceDelete($country),
            'restore'     => fn() => $this->session->restore($country),
        ];
        foreach ($writes as $name => $write) {
            try {
                $write();
                self::fail("{$name}() took a read-only entity.");
            } catch (ReadOnlyException) {
            }
        }
        $this->session->flush();

        self::assertSame([['id' => 1, 'name' => 'Brazil']], $this->connection->fetchAll('SELECT id, name FROM countries'));
    }

    #[Test]
    public function onlyASoftDeletedEntityCanBeRestored(): void
    {
        $this->expectException(EntityNotSoftDeletableException::class);

        $this->session->restore(new NoteFixture(1, 'deleted for good'));
    }
}
