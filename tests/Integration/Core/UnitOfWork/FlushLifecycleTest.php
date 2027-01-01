<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\CommentFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\NoteFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\PostFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\RecordingFlushListener;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── FlushLifecycleTest ───────────────────────────────────────────────

/**
 * What one flush writes and in which order, on SQLite in memory: the SQL
 * and bindings of each statement, the lifecycle callbacks, the flush
 * listeners, the outbox rows, and the state the unit of work keeps after
 * a commit or a failure (ADR-003, ADR-010, ADR-014; SPEC-001 §4.1).
 */
final class FlushLifecycleTest extends TestCase
{
    private const array SCHEMA = [
        'CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL UNIQUE, status TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 0, created_at TEXT NULL, updated_at TEXT NULL, deleted_at TEXT NULL)',
        'CREATE TABLE comments (id INTEGER PRIMARY KEY, body TEXT NOT NULL, deleted_at TEXT NULL)',
        'CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT NOT NULL)',
        'CREATE TABLE note_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, entity_class TEXT NOT NULL, entity_id TEXT NOT NULL, actor_id TEXT NULL, changes TEXT NOT NULL, created_at TEXT NOT NULL)',
        'CREATE TABLE orm_outbox (event_id TEXT NOT NULL UNIQUE, event_type TEXT NOT NULL, payload TEXT NOT NULL, occurred_at TEXT NOT NULL)',
    ];

    private InMemoryQueryLogger $log;
    private Connection $connection;
    private BehaviorRegistry $behaviors;
    private Session $session;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = Databases::sqlite($this->log);
        foreach (self::SCHEMA as $ddl) {
            $this->connection->execute($ddl);
        }
        $this->behaviors = SessionFactory::timestampable();
        $this->session   = SessionFactory::create($this->connection, $this->behaviors);
        $this->log->reset();
    }

    #[Test]
    public function resettingReleasesTheWrittenGraphWithoutWaitingForCycleCollection(): void
    {
        $post = new PostFixture('Worker', 'draft');
        $reference = \WeakReference::create($post);
        $this->session->persist($post);
        $this->session->flush();
        $this->session->resetForRequest();
        unset($post);
        self::assertNull($reference->get());
    }

    #[Test]
    public function aStaleRemovalRollsBackAnEarlierInsert(): void
    {
        $this->insertPost(1, 'Original');
        $stale = $this->findPost(1);
        $this->connection->execute('UPDATE posts SET version = version + 1 WHERE id = 1');
        $this->session->persist(new PostFixture('Other', 'draft'));
        $this->session->remove($stale);
        try {
            $this->session->flush();
            self::fail('Concurrent change went undetected');
        } catch (\KaririCode\ORM\Exception\OptimisticLockException) {
            self::assertCount(1, $this->connection->fetchAll('SELECT * FROM posts'));
            self::assertSame(1, $this->findPost(1)->version);
        }
    }

    #[Test]
    public function aForgedVersionCannotForceAWrite(): void
    {
        $this->insertPost(1, 'Original');
        $stale = $this->findPost(1);
        $this->connection->execute('UPDATE posts SET version = 1 WHERE id = 1');
        $stale->version = 1;
        $stale->title = 'Bypass';
        $this->expectException(\KaririCode\ORM\Exception\OptimisticLockException::class);
        $this->session->flush();
    }

    #[Test]
    public function insertBindsEveryInsertableColumnAndStartsTheVersionAtZero(): void
    {
        $post = new PostFixture('First', 'draft');
        $this->session->persist($post);
        $this->session->flush();

        $insert = $this->statements('INSERT INTO posts');
        self::assertCount(1, $insert);
        self::assertSame(
            'INSERT INTO posts (created_at, updated_at, deleted_at, title, status, version) VALUES (:created_at, :updated_at, :deleted_at, :title, :status, :__version_init)',
            $insert[0]['sql'],
        );
        self::assertSame(['created_at', 'updated_at', 'deleted_at', 'title', 'status', '__version_init'], array_keys($insert[0]['bindings']));
        self::assertSame(['First', 'draft', 0, null], [
            $insert[0]['bindings']['title'],
            $insert[0]['bindings']['status'],
            $insert[0]['bindings']['__version_init'],
            $insert[0]['bindings']['deleted_at'],
        ]);
        self::assertSame(['title' => 'First', 'status' => 'draft', 'version' => 0], $this->row('posts', 1, 'title', 'status', 'version'));
        self::assertNotNull($this->row('posts', 1, 'created_at')['created_at']);
        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    public function anInsertedEntityIsInTheIdentityMapUnderItsGeneratedId(): void
    {
        $post = new PostFixture('First', 'draft');
        $this->session->persist($post);
        $this->session->flush();

        self::assertSame(1, $post->id);
        $this->log->reset();
        self::assertSame($post, $this->session->getRepository(PostFixture::class)->find(1));
        self::assertSame([], $this->log->all(), 'the second find is answered by the identity map');
    }

    #[Test]
    public function updateSetsTheChangedColumnsAndBumpsTheVersion(): void
    {
        $this->insertPost(1, 'First');
        $post = $this->findPost(1);

        $post->title = 'First, edited';
        $this->log->reset();
        $this->session->flush();

        $update = $this->statements('UPDATE posts');
        self::assertCount(1, $update);
        self::assertSame(
            'UPDATE posts SET updated_at = :__set_updated_at, title = :__set_title, version = version + 1 WHERE id = :__where_id AND version = :__version_expected',
            $update[0]['sql'],
        );
        self::assertSame(['__set_updated_at', '__set_title', '__where_id', '__version_expected'], array_keys($update[0]['bindings']));
        self::assertSame(['First, edited', 1, 0], [
            $update[0]['bindings']['__set_title'],
            $update[0]['bindings']['__where_id'],
            $update[0]['bindings']['__version_expected'],
        ]);
        self::assertSame(['title' => 'First, edited', 'version' => 1], $this->row('posts', 1, 'title', 'version'));
        self::assertNotNull($this->row('posts', 1, 'updated_at')['updated_at'], 'Timestampable stamps updated_at on UPDATE');
        self::assertNotNull($post->updatedAt);
        self::assertSame(1, $post->version);
        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    public function everyDirtyEntityOfAFlushIsWritten(): void
    {
        $this->insertPost(1, 'One');
        $this->insertPost(2, 'Two');
        $one = $this->findPost(1);
        $two = $this->findPost(2);

        $one->title = 'One, edited';
        $two->title = 'Two, edited';
        $this->session->flush();

        self::assertSame('One, edited', $this->row('posts', 1, 'title')['title']);
        self::assertSame('Two, edited', $this->row('posts', 2, 'title')['title']);
    }

    #[Test]
    public function aFlushWithoutChangesNotifiesNoListener(): void
    {
        $this->insertPost(1, 'Untouched');
        $this->findPost(1);
        $listener = new RecordingFlushListener();
        $this->session->addFlushListener($listener);

        $this->log->reset();
        $this->session->flush();

        self::assertSame([], $listener->before);
        self::assertSame([], $listener->after);
        self::assertSame([], $this->log->all());
    }

    #[Test]
    public function oneFlushWritesEveryKindOfChangeAndReportsIt(): void
    {
        $this->insertPost(1, 'Kept');
        $this->insertPost(2, 'Removed');
        $this->insertPost(3, 'Purged');
        $this->insertPost(4, 'Trashed', deletedAt: '2026-01-01 00:00:00');
        $kept    = $this->findPost(1);
        $removed = $this->findPost(2);
        $purged  = $this->findPost(3);
        $repository = $this->session->getRepository(PostFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $repository);
        $trashed = $repository->withTrashed()->find(4);
        self::assertInstanceOf(PostFixture::class, $trashed);

        $new = new PostFixture('New', 'draft');
        $new->record('post.created');
        $this->session->persist($new);
        $kept->title = 'Kept, edited';
        $kept->record('post.renamed');
        $removed->record('post.removed');
        $this->session->remove($removed);
        $purged->record('post.purged');
        $this->session->forceDelete($purged);
        $this->session->restore($trashed);

        $listener = new RecordingFlushListener();
        $this->session->addFlushListener($listener);
        $this->session->flush();

        $expected = ['inserts' => [$new], 'updates' => [$kept], 'deletes' => [$removed], 'restores' => [$trashed], 'forceDeletes' => [$purged]];
        self::assertSame([$expected], $listener->before);
        self::assertCount(1, $listener->after);
        $after = $listener->after[0];
        self::assertSame(['post.created', 'post.renamed', 'post.removed', 'post.purged'], array_map(static fn(DomainEvent $e): string => $e->eventType, $after['events']), 'postFlush gets the events the flush wrote to the outbox');
        unset($after['events']);
        self::assertSame($expected, $after);

        self::assertSame(['prePersist', 'postPersist'], $new->calls);
        self::assertSame(['preUpdate', 'postUpdate'], $kept->calls);
        self::assertSame(['preRemove', 'postRemove'], $removed->calls);

        self::assertSame(
            ['post.created', 'post.renamed', 'post.removed', 'post.purged'],
            array_column($this->connection->fetchAll('SELECT event_type FROM orm_outbox ORDER BY rowid'), 'event_type'),
        );

        self::assertSame('Kept, edited', $this->row('posts', 1, 'title')['title']);
        self::assertNotNull($this->row('posts', 2, 'deleted_at')['deleted_at']);
        self::assertNotNull($removed->deletedAt);
        self::assertNull($this->connection->fetchOne('SELECT id FROM posts WHERE id = 3'));
        self::assertNull($this->row('posts', 4, 'deleted_at')['deleted_at']);
        self::assertNull($trashed->deletedAt);
        self::assertSame('New', $this->row('posts', 5, 'title')['title']);

        self::assertSame(
            ['inserts' => [], 'updates' => [], 'deletes' => [], 'restores' => [], 'forceDeletes' => []],
            $this->session->pendingChanges(),
            'a committed flush leaves nothing queued',
        );
    }

    #[Test]
    public function aForceDeletedEntityLeavesTheIdentityMap(): void
    {
        $this->insertPost(1, 'Purged');
        $repository = $this->session->getRepository(PostFixture::class);
        $post       = $repository->find(1);
        self::assertNotNull($post);

        $this->session->forceDelete($post);
        $this->session->flush();

        self::assertNull($repository->find(1));
    }

    #[Test]
    public function softDeleteCascadesToTheLoadedComments(): void
    {
        $this->insertPost(1, 'With comments');
        $this->connection->execute("INSERT INTO comments (id, body) VALUES (10, 'a'), (11, 'b'), (12, 'not loaded'), (13, 'pinned')");
        $post           = $this->findPost(1);
        $comments       = $this->session->getRepository(CommentFixture::class);
        $first          = $comments->find(10);
        $second         = $comments->find(11);
        $pinned         = $comments->find(13);
        self::assertNotNull($first);
        self::assertNotNull($second);
        $post->comments = [$first, $second];
        $post->pinned   = $pinned;

        $this->session->remove($post);
        $this->session->flush();

        self::assertNotNull($this->row('comments', 10, 'deleted_at')['deleted_at']);
        self::assertNotNull($this->row('comments', 11, 'deleted_at')['deleted_at']);
        self::assertNull($this->row('comments', 12, 'deleted_at')['deleted_at']);
        self::assertNotNull($this->row('comments', 13, 'deleted_at')['deleted_at']);
        self::assertNotNull($first->deletedAt);
        self::assertNotNull($second->deletedAt);
    }

    #[Test]
    public function anAuditedUpdateWritesItsChangeRowInTheSameFlush(): void
    {
        $this->connection->execute("INSERT INTO notes (id, body) VALUES (7, 'before')");
        $this->behaviors->setActorId('user-42');
        $note = $this->session->getRepository(NoteFixture::class)->find(7);
        self::assertNotNull($note);

        $note->body = 'after';
        $this->session->flush();

        $audit = $this->connection->fetchAll('SELECT entity_class, entity_id, actor_id, changes FROM note_audit');
        self::assertSame([[
            'entity_class' => NoteFixture::class,
            'entity_id'    => '7',
            'actor_id'     => 'user-42',
            'changes'      => '{"body":["before","after"]}',
        ]], $audit);
        self::assertSame('after', $this->connection->fetchOne('SELECT body FROM notes WHERE id = 7')['body'] ?? null);
    }

    #[Test]
    public function aFailedFlushRollsBackAndDetachesEveryEntity(): void
    {
        $this->insertPost(1, 'Taken');
        $loaded = $this->findPost(1);
        $this->session->persist(new PostFixture('Fresh', 'draft'));
        $this->session->persist(new PostFixture('Taken', 'draft'));

        $error = null;
        try {
            $this->session->flush();
        } catch (QueryException $e) {
            $error = $e;
        }

        self::assertNotNull($error, 'the duplicate title fails the flush');
        self::assertFalse($this->connection->inTransaction());
        self::assertNull($this->connection->fetchOne("SELECT id FROM posts WHERE title = 'Fresh'"), 'the first INSERT is rolled back');
        self::assertTrue($this->session->unitOfWork->isEmpty());
        self::assertNotSame($loaded, $this->findPost(1), 'the identity map was cleared: find() reloads');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function insertPost(int $id, string $title, ?string $deletedAt = null): void
    {
        $this->connection->execute(
            "INSERT INTO posts (id, title, status, deleted_at) VALUES (:id, :title, 'draft', :deleted)",
            ['id' => $id, 'title' => $title, 'deleted' => $deletedAt],
        );
    }

    private function findPost(int $id): PostFixture
    {
        $post = $this->session->getRepository(PostFixture::class)->find($id);
        self::assertInstanceOf(PostFixture::class, $post);

        return $post;
    }

    /** @return array<string, mixed> */
    private function row(string $table, int $id, string ...$columns): array
    {
        $row = $this->connection->fetchOne(
            sprintf('SELECT %s FROM %s WHERE id = :id', implode(', ', $columns), $table),
            ['id' => $id],
        );
        self::assertNotNull($row, "{$table} #{$id} exists");

        return $row;
    }

    /** @return list<array{sql: string, bindings: array<int|string, mixed>, durationMs: float}> */
    private function statements(string $prefix): array
    {
        return array_values(array_filter(
            $this->log->all(),
            static fn(array $query): bool => str_starts_with($query['sql'], $prefix),
        ));
    }

    /** The restore expected the version that the update of the same flush had just replaced. */
    #[Test]
    public function aTrashedEntityIsRestoredAndEditedInOneFlush(): void
    {
        $this->insertPost(4, 'Trashed', deletedAt: '2026-01-01 00:00:00');
        $repository = $this->session->getRepository(PostFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $repository);
        $post = $repository->withTrashed()->find(4);
        self::assertInstanceOf(PostFixture::class, $post);
        $post->title = 'Back, edited';
        $this->session->restore($post);
        $this->session->flush();

        self::assertSame(['title' => 'Back, edited', 'deleted_at' => null], $this->row('posts', 4, 'title', 'deleted_at'));
        $post->title = 'And again';
        $this->session->flush();
        self::assertSame(['title' => 'And again'], $this->row('posts', 4, 'title'));
    }

    /** The entity was no longer managed, so what changed after restore() was lost. */
    #[Test]
    public function restoreTakesBackARemovalThatIsNotFlushed(): void
    {
        $this->insertPost(1, 'Kept');
        $post = $this->findPost(1);
        $this->session->remove($post);
        $this->session->restore($post);
        $post->title = 'Kept, edited';
        $this->session->flush();

        self::assertSame(['title' => 'Kept, edited', 'deleted_at' => null], $this->row('posts', 1, 'title', 'deleted_at'));
    }
}
