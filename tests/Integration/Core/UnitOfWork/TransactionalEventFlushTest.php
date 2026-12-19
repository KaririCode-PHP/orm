<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Contract\FlushListener;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Event\DomainEventPublisher;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Exception\OutboxEventConflictException;
use KaririCode\ORM\Tests\Integration\Core\Outbox\CollisionEvent;
use KaririCode\ORM\Exception\TransactionException;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\TransactionalPost;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\RecordedEventIds;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TransactionalEventFlushTest extends TestCase
{
    private Connection $connection;
    private Session $session;

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        $this->connection->execute('CREATE TABLE transactional_posts (id INTEGER PRIMARY KEY)');
        $this->connection->execute('CREATE TABLE orm_outbox (event_id TEXT PRIMARY KEY, event_type TEXT NOT NULL, payload TEXT NOT NULL, occurred_at TEXT NOT NULL)');
        $this->session = SessionFactory::create($this->connection);
    }

    #[Test]
    public function onlyEventsWrittenByTheFlushAreAcknowledgedOnOuterCommit(): void
    {
        $post = new TransactionalPost(1);
        $first = $post->record('post.created');

        $this->connection->beginTransaction();
        $this->session->persist($post);
        $this->session->flush();
        self::assertSame([$first], $post->pendingDomainEvents());
        $second = $post->record('post.viewed');
        $this->connection->commit();

        self::assertSame([$second], $post->pendingDomainEvents());
        self::assertSame([['event_id' => $first->eventId]], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
        $this->session->flush();
        self::assertSame([], $post->pendingDomainEvents());
        self::assertCount(2, $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
    }

    #[Test]
    public function rollingBackASavepointDoesNotAcknowledgeItsEvents(): void
    {
        $post = new TransactionalPost(1);
        $this->session->persist($post);
        $this->session->flush();
        $event = $post->record('post.viewed');

        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $this->session->flush();
        self::assertSame([$event], $post->pendingDomainEvents());
        self::assertCount(1, $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
        $this->connection->rollBack();

        self::assertSame([$event], $post->pendingDomainEvents());
        self::assertSame([], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
        $this->session->flush(); // Re-stage in the same outer transaction.
        self::assertNotSame([], $post->pendingDomainEvents());
        $this->connection->commit();

        self::assertSame([], $post->pendingDomainEvents());
        self::assertSame([['event_id' => $event->eventId]], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
    }

    #[Test]
    public function aFailedOutboxWriteKeepsTheEventPendingAndRollsBackTheInsert(): void
    {
        $post = new TransactionalPost(1);
        $event = $post->record('post.created');
        $this->connection->execute('ALTER TABLE orm_outbox RENAME TO unavailable_outbox');
        $this->session->persist($post);

        try {
            $this->session->flush();
            self::fail('An unavailable outbox must fail the flush.');
        } catch (QueryException) {
            self::assertSame([$event], $post->pendingDomainEvents());
            self::assertSame([], $this->connection->fetchAll('SELECT id FROM transactional_posts'));
            self::assertFalse($this->connection->inTransaction());
        }

        $this->connection->execute('ALTER TABLE unavailable_outbox RENAME TO orm_outbox');
        $this->session->persist($post);
        $this->session->flush();

        self::assertSame([], $post->pendingDomainEvents());
        self::assertSame([['event_id' => $event->eventId]], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
    }

    #[Test]
    public function anExplicitFlushAndTheOuterAutoFlushPublishTheEventOnce(): void
    {
        $published = new RecordedEventIds();
        $this->session->addFlushListener(new DomainEventPublisher($published->record(...)));
        $post = new TransactionalPost(1);
        $event = $post->record('post.created');

        $this->session->transactional(static function (Session $session) use ($post): void {
            $session->persist($post);
            $session->flush();
        });

        self::assertSame([$event->eventId], $published->all());
        self::assertSame([], $post->pendingDomainEvents());
        self::assertCount(1, $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
    }

    #[Test]
    public function aPayloadConflictIsNotHiddenByTheEarlierFlushInTheSameTransaction(): void
    {
        $post = new TransactionalPost(1);
        $first = new CollisionEvent('stable', ['number' => 1]);
        $second = new CollisionEvent('stable', ['number' => '1']);
        $post->recordEvent($first);
        $published = new RecordedEventIds();
        $this->session->addFlushListener(new DomainEventPublisher($published->record(...)));

        try {
            $this->session->transactional(static function (Session $session) use ($post, $second): void {
                $session->persist($post);
                $session->flush();
                $post->recordEvent($second);
            });
            self::fail('A second flush must not acknowledge the different payload.');
        } catch (OutboxEventConflictException $error) {
            self::assertSame(5240, $error->getCode());
        }

        self::assertSame([], $published->all());
        self::assertSame([$first, $second], $post->pendingDomainEvents());
        self::assertSame([], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
        self::assertSame([], $this->connection->fetchAll('SELECT id FROM transactional_posts'));
    }

    #[Test]
    public function anExternalRollbackDetachesAnInsertedEntityFromTheWarmIdentityMap(): void
    {
        $post = new TransactionalPost(1);
        $event = $post->record('post.created');

        $this->connection->beginTransaction();
        $this->session->persist($post);
        $this->session->flush();
        self::assertSame($post, $this->session->getRepository(TransactionalPost::class)->find(1));
        $this->connection->rollBack();

        self::assertNull($this->session->getRepository(TransactionalPost::class)->find(1));
        self::assertSame([$event], $post->pendingDomainEvents());
        self::assertSame([], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));

        $this->session->persist($post);
        $this->session->flush();
        self::assertSame($post, $this->session->getRepository(TransactionalPost::class)->find(1));
        self::assertSame([], $post->pendingDomainEvents());
    }

    #[Test]
    public function outerRollbackKeepsEventsPendingAndAllowsReplay(): void
    {
        $post = new TransactionalPost(1);
        $this->session->persist($post);
        $this->session->flush();
        $event = $post->record('post.viewed');

        $this->connection->beginTransaction();
        $this->session->flush();
        $this->session->flush();
        self::assertCount(1, $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
        $this->connection->rollBack();

        self::assertSame([$event], $post->pendingDomainEvents());
        self::assertSame([], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
        $this->session->flush();

        self::assertSame([], $post->pendingDomainEvents());
        self::assertSame([['event_id' => $event->eventId]], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
    }

    #[Test]
    public function failedOuterCommitDoesNotPublishOrAcknowledgeEvents(): void
    {
        $published = new RecordedEventIds();
        $this->session->addFlushListener(new DomainEventPublisher($published->record(...)));
        $post = new TransactionalPost(1);
        $this->session->persist($post);
        $this->session->flush();
        $event = $post->record('post.viewed');

        $this->connection->execute('PRAGMA foreign_keys = ON');
        $this->connection->execute('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
        $this->connection->execute('CREATE TABLE child (parent_id INTEGER REFERENCES parent (id) DEFERRABLE INITIALLY DEFERRED)');
        $this->connection->beginTransaction();
        $this->session->flush();
        $this->connection->execute('INSERT INTO child (parent_id) VALUES (99)');

        try {
            $this->connection->commit();
            self::fail('The deferred foreign key must reject the commit.');
        } catch (TransactionException) {
            self::assertFalse($this->connection->inTransaction());
        }

        self::assertSame([], $published->all());
        self::assertSame([$event], $post->pendingDomainEvents());
        self::assertSame([], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
        $this->session->flush();

        self::assertSame([$event->eventId], $published->all());
        self::assertSame([], $post->pendingDomainEvents());
        self::assertSame([['event_id' => $event->eventId]], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
    }
    #[Test]
    public function failedPreFlushPreservesPendingEventsWithoutWriting(): void
    {
        $post = new TransactionalPost(1);
        $event = $post->record('post.created');
        $listener = new class implements FlushListener {
            public bool $reject = true;

            #[\Override]
            public function preFlush(array $pendingChanges): void
            {
                if ($this->reject) {
                    throw new \RuntimeException('preFlush rejected');
                }
            }

            #[\Override]
            public function postFlush(array $flushedChanges): void {}
        };
        $this->session->addFlushListener($listener);
        $this->session->persist($post);

        try {
            $this->session->flush();
            self::fail('The listener must reject the flush.');
        } catch (\RuntimeException $failure) {
            self::assertSame('preFlush rejected', $failure->getMessage());
        }

        self::assertFalse($this->connection->inTransaction());
        self::assertSame([$event], $post->pendingDomainEvents());
        self::assertSame([], $this->connection->fetchAll('SELECT id FROM transactional_posts'));
        self::assertSame([], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));

        $listener->reject = false;
        $this->session->persist($post);
        $this->session->flush();

        self::assertSame([], $post->pendingDomainEvents());
        self::assertSame([['event_id' => $event->eventId]], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
    }

    #[Test]
    public function requestResetDoesNotPublishPreviousTenantsPendingEvents(): void
    {
        $published = new RecordedEventIds();
        $this->session->addFlushListener(new DomainEventPublisher($published->record(...)));
        $this->session->setTenant('acme');
        $first = new TransactionalPost(1);
        $firstEvent = $first->record('post.created');
        $this->connection->beginTransaction();
        $this->session->persist($first);
        $this->session->flush();
        $this->session->resetForRequest();

        self::assertFalse($this->connection->inTransaction());
        self::assertSame([$firstEvent], $first->pendingDomainEvents());
        self::assertSame([], $published->all());
        self::assertSame([], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));

        $this->session->setTenant('globex');
        $second = new TransactionalPost(1);
        $secondEvent = $second->record('post.created');
        $this->session->persist($second);
        $this->session->flush();

        self::assertSame([$secondEvent->eventId], $published->all());
        self::assertSame([$firstEvent], $first->pendingDomainEvents());
        self::assertSame([], $second->pendingDomainEvents());
        self::assertSame([['event_id' => $secondEvent->eventId]], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
    }

}
