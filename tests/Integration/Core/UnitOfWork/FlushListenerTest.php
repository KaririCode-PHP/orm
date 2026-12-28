<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Flush\FlushListenerRegistry;
use KaririCode\ORM\Exception\FlushListenerException;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\FailingFlushListener;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\NoteFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\RecordingFlushListener;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── FlushListenerTest ────────────────────────────────────────────────

/** What a listener sees of a flush, and what its failure does (SPEC-001 §4.1). */
final class FlushListenerTest extends TestCase
{
    private Connection $connection;
    private Session $session;

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        $this->connection->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT NOT NULL)');
        $this->session = SessionFactory::create($this->connection);
    }

    #[Test]
    public function aFailureBeforeTheFlushWritesNothing(): void
    {
        $refused = new \DomainException('The period is closed.');
        $after   = new RecordingFlushListener();
        $this->session->addFlushListener(new FailingFlushListener(before: $refused));
        $this->session->addFlushListener($after);

        self::assertSame($refused, $this->failureOf(fn() => $this->write(1)));
        self::assertSame([], $this->ids());
        self::assertSame([], $after->before);
        self::assertSame([], $after->after);
        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    public function aFailureAfterTheFlushIsReportedOnceEveryListenerRan(): void
    {
        $first = new \DomainException('The index is away.');
        $last  = new RecordingFlushListener();
        $this->session->addFlushListener(new FailingFlushListener(after: $first));
        $this->session->addFlushListener(new FailingFlushListener(after: new \DomainException('The mailer is away.')));
        $this->session->addFlushListener($last);

        $failure = $this->failureOf(fn() => $this->write(1));

        self::assertInstanceOf(FlushListenerException::class, $failure);
        self::assertStringContainsString('2 postFlush', $failure->getMessage());
        self::assertSame($first, $failure->getPrevious());
        self::assertCount(1, $last->after);
        self::assertSame([1], $this->ids(), 'The rows were committed before the listeners ran.');
        self::assertSame([], $this->session->pendingChanges()['inserts']);
    }

    #[Test]
    public function aListenerRunsOncePerRegistrationAndNoMoreAfterItsRemoval(): void
    {
        $twice = new RecordingFlushListener();
        $other = new RecordingFlushListener();
        $this->session->addFlushListener($twice);
        $this->session->addFlushListener($other);
        $this->session->addFlushListener($twice);

        $this->write(1);
        $this->session->removeFlushListener($twice);
        $this->write(2);

        self::assertCount(2, $twice->before);
        self::assertCount(2, $twice->after);
        self::assertCount(2, $other->before);
        self::assertCount(2, $other->after);
    }

    #[Test]
    public function theRegistryCountsItsRegistrations(): void
    {
        $registry = new FlushListenerRegistry();
        $listener = new RecordingFlushListener();
        self::assertSame(0, $registry->count());

        $registry->register($listener);
        $registry->register(new RecordingFlushListener());
        $registry->register($listener);
        self::assertSame(3, $registry->count());

        $registry->deregister($listener);
        self::assertSame(1, $registry->count());
    }

    private function write(int $id): void
    {
        $this->session->persist(new NoteFixture($id, 'a note'));
        $this->session->flush();
    }

    /** @param \Closure(): mixed $call */
    private function failureOf(\Closure $call): ?\Throwable
    {
        try {
            $call();

            return null;
        } catch (\Throwable $failure) {
            return $failure;
        }
    }

    /** @return list<mixed> */
    private function ids(): array
    {
        return array_column($this->connection->fetchAll('SELECT id FROM notes ORDER BY id'), 'id');
    }
}
