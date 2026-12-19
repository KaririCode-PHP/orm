<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Event\DomainEventPublisher;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\PostFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\RecordingFlushListener;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── AfterCommitFlushTest ─────────────────────────────────────────────

/**
 * Inside Session::transactional() the post-callbacks, the postFlush
 * listeners and the published events wait for the outer COMMIT and never
 * see a rolled-back flush (SPEC-001 §4.1).
 */
final class AfterCommitFlushTest extends TestCase
{
    private Connection             $connection;
    private Session                $session;
    private RecordingFlushListener $listener;

    /** @var list<string> */
    private array $published = [];

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        $this->connection->execute('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL UNIQUE, status TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 0, created_at TEXT NULL, updated_at TEXT NULL, deleted_at TEXT NULL)');
        $this->connection->execute('CREATE TABLE orm_outbox (event_id TEXT NOT NULL UNIQUE, event_type TEXT NOT NULL, payload TEXT NOT NULL, occurred_at TEXT NOT NULL)');
        $this->session  = SessionFactory::create($this->connection);
        $this->listener = new RecordingFlushListener();
        $this->session->addFlushListener($this->listener);
        $this->session->addFlushListener(new DomainEventPublisher(function (DomainEvent $event): void {
            $this->published[] = $event->eventType;
        }));
    }

    #[Test]
    public function anEventOnlyChangeIsRecordedExactlyOnce(): void
    {
        $post = new PostFixture('Unchanged', 'draft');
        $this->session->persist($post);
        $this->session->flush();
        $post->record('post.viewed');
        $this->session->flush();
        $this->session->flush();
        self::assertSame(['post.viewed'], $this->published);
        self::assertCount(1, $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
        self::assertSame(0, $post->version);
    }

    #[Test]
    public function aFlushOfItsOwnRunsThePostHooksAtOnce(): void
    {
        $post = new PostFixture('Alone', 'draft');
        $post->record('post.created');
        $this->session->persist($post);
        $this->session->flush();

        self::assertSame(['prePersist', 'postPersist'], $post->calls);
        self::assertCount(1, $this->listener->after);
        self::assertSame(['post.created'], $this->published);
    }

    #[Test]
    public function insideATransactionThePostHooksWaitForTheOuterCommit(): void
    {
        $post = new PostFixture('Inside', 'draft');
        $post->record('post.created');

        $this->session->transactional(function (Session $session) use ($post): void {
            $session->persist($post);
            $session->flush();

            self::assertSame(['prePersist'], $post->calls, 'the flush committed a savepoint only');
            self::assertSame([], $this->listener->after);
            self::assertSame([], $this->published);
        });

        self::assertSame(['prePersist', 'postPersist'], $post->calls);
        self::assertCount(1, $this->listener->after, 'the flush inside and the one transactional() ends with: one wrote');
        self::assertSame(['post.created'], $this->published);
    }

    #[Test]
    public function aRolledBackTransactionRunsNoPostHook(): void
    {
        $post = new PostFixture('Rolled back', 'draft');
        $post->record('post.created');

        $failure = null;
        try {
            $this->session->transactional(function (Session $session) use ($post): void {
                $session->persist($post);
                $session->flush();

                throw new \DomainException('the use case fails after the flush');
            });
        } catch (\DomainException $e) {
            $failure = $e;
        }
        self::assertSame('the use case fails after the flush', $failure->getMessage(), 'transactional() rethrows');

        self::assertSame(['prePersist'], $post->calls);
        self::assertSame([], $this->listener->after);
        self::assertSame([], $this->published, 'no event of a rolled-back flush is published');
        self::assertNull($this->connection->fetchOne("SELECT id FROM posts WHERE title = 'Rolled back'"));
        self::assertSame([], $this->connection->fetchAll('SELECT event_id FROM orm_outbox'));
        self::assertNull($this->session->getRepository(PostFixture::class)->find($post->id));
    }
}
