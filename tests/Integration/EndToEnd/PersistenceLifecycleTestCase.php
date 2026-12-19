<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\EndToEnd;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Session;
use KaririCode\ORM\Exception\OptimisticLockException;
use KaririCode\ORM\Exception\InvalidCursorException;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Pagination\CursorPage;
use KaririCode\ORM\Tests\Integration\EndToEnd\Fixture\ArticleFixture;
use KaririCode\ORM\Tests\Integration\EndToEnd\Fixture\StatusIs;
use KaririCode\ORM\Tests\Support\SessionFactory;
use KaririCode\ORM\Tests\Integration\EndToEnd\Fixture\PageEntry;
use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Exception\InvalidChunkSizeException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── PersistenceLifecycleTestCase ─────────────────────────────────────

/**
 * Persistence scenarios run unchanged against every supported database.
 * Each test pins a defect fixed in V4.6.x so it cannot silently regress.
 */
abstract class PersistenceLifecycleTestCase extends TestCase
{
    protected Connection          $connection;
    protected InMemoryQueryLogger $log;
    protected Session       $em;

    abstract protected function connect(InMemoryQueryLogger $logger): Connection;

    /** @return list<string> DDL creating an empty `articles` table */
    abstract protected function schema(): array;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = $this->connect($this->log);
        foreach ($this->schema() as $ddl) {
            $this->connection->execute($ddl);
        }
        $this->em = SessionFactory::create($this->connection);
    }

    #[Test]
    public function lookaheadNeverSchedulesAnInvisibleWrite(): void
    {
        $this->connection->execute('CREATE TEMPORARY TABLE page_entries (entry_key INT PRIMARY KEY, label VARCHAR(40))');
        $this->connection->execute("INSERT INTO page_entries VALUES (1, 'FIRST'), (2, 'second')");
        $repo = $this->em->getRepository(PageEntry::class);
        $this->connection->beginTransaction();
        try {
            $first = $repo->paginate(null, 1);
            self::assertTrue($first->hasMore);
            self::assertSame(['entry_key' => 1], CursorPage::decodeCursor((string) $first->nextCursor));
            self::assertSame([], $this->em->pendingChanges()['updates']);
            $this->em->flush();
            self::assertSame([], $this->em->pendingChanges()['updates']);
            self::assertSame('second', $this->connection->fetchOne('SELECT label FROM page_entries WHERE entry_key = 2')['label'] ?? null);
        } finally {
            $this->connection->rollBack();
        }
        self::assertSame([], $this->em->pendingChanges()['updates']);
        self::assertSame('second', $this->connection->fetchOne('SELECT label FROM page_entries WHERE entry_key = 2')['label'] ?? null);

        $last = $repo->paginate(null, 1, $first->nextCursor);
        self::assertSame('SECOND', $last->items[0]->label);
        self::assertFalse($last->hasMore);
        self::assertNull($last->nextCursor);
        self::assertSame([$last->items[0]], $this->em->pendingChanges()['updates']);
    }

    #[Test]
    public function paginationDefersCallbackFailureUntilTheRowIsVisible(): void
    {
        $this->connection->execute('CREATE TEMPORARY TABLE page_entries (entry_key INT PRIMARY KEY, label VARCHAR(40))');
        $repo = $this->em->getRepository(PageEntry::class);
        $empty = $repo->paginate(null, 1);
        self::assertSame([], $empty->items);
        self::assertFalse($empty->hasMore);
        self::assertNull($empty->nextCursor);

        $this->connection->execute("INSERT INTO page_entries VALUES (1, 'FIRST'), (2, 'reject')");
        $managed = $repo->get(1);
        $managed->label = 'local';
        $page = $repo->paginate(null, 1);
        self::assertSame([$managed], $page->items);
        self::assertSame('local', $page->items[0]->label);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Rejected on load');
        $repo->paginate(null, 1, $page->nextCursor);
    }

    #[Test]
    public function invalidPageSizesFailBeforeQuerying(): void
    {
        $repo = $this->em->getRepository(ArticleFixture::class);
        $this->log->reset();
        foreach ([0, -1, PHP_INT_MIN] as $limit) {
            try {
                $repo->paginate(null, $limit);
                self::fail('Expected an invalid page size');
            } catch (InvalidChunkSizeException $error) {
                self::assertSame(5331, $error->getCode());
                self::assertSame('[ORM_5331] limit must be at least 1.', $error->getMessage());
            }
        }
        self::assertSame([], $this->log->all());
    }

    #[Test]
    public function invalidScanSizesFailBeforeQuerying(): void
    {
        $repo = $this->em->getRepository(ArticleFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $repo);
        $this->log->reset();
        try {
            $repo->scan(0)->current();
            self::fail('Expected an invalid scan size');
        } catch (InvalidChunkSizeException $error) {
            self::assertSame('[ORM_5331] size must be at least 1.', $error->getMessage());
        }
        self::assertSame([], $this->log->all());
    }

    #[Test]
    public function insertReadsBackIdentityAndKeepsEntityManaged(): void
    {
        $article = new ArticleFixture('Draft title', 'draft');
        $this->em->persist($article);
        $this->em->flush();

        self::assertSame(1, $article->id);
        self::assertNotNull($article->createdAt);

        $article->title = 'Edited after insert';
        $this->em->flush();

        self::assertSame('Edited after insert', $this->column(1, 'title'));
    }

    #[Test]
    public function consecutiveFlushesKeepPersistingChanges(): void
    {
        $this->insertRow('First', 'draft');
        $article = $this->em->getRepository(ArticleFixture::class)->find(1);
        self::assertNotNull($article);

        $article->title = 'A';
        $this->em->flush();
        $article->title = 'B';
        $this->em->flush();

        self::assertSame('B', $this->column(1, 'title'));
        self::assertSame(2, filter_var($this->column(1, 'version'), FILTER_VALIDATE_INT));
    }

    #[Test]
    public function onlyChangedEntitiesAreUpdated(): void
    {
        $this->insertRow('One', 'draft');
        $this->insertRow('Two', 'draft');
        $repo = $this->em->getRepository(ArticleFixture::class);
        $one  = $repo->find(1);
        self::assertNotNull($one);
        $repo->find(2);

        $one->title = 'One (edited)';
        $this->log->reset();
        $this->em->flush();

        self::assertCount(1, $this->updateStatements());
        self::assertNull($this->column(2, 'updated_at'));
        self::assertSame(0, filter_var($this->column(2, 'version'), FILTER_VALIDATE_INT));

        $this->log->reset();
        $this->em->flush();

        self::assertCount(0, $this->updateStatements());
        self::assertNull($this->column(2, 'updated_at'));
    }

    #[Test]
    public function orSpecificationCannotBypassSoftDeleteFilter(): void
    {
        $this->insertRow('Visible', 'draft');
        $this->insertRow('Deleted', 'published', deletedAt: '2026-01-01 00:00:00');

        $found = $this->em->getRepository(ArticleFixture::class)
            ->findAll((new StatusIs('draft'))->or(new StatusIs('published')));

        self::assertCount(1, $found);
        self::assertSame('Visible', $found[0]->title);
    }

    #[Test]
    public function optimisticLockUsesHydratedVersion(): void
    {
        $this->insertRow('Contended', 'draft');
        $article = $this->em->getRepository(ArticleFixture::class)->find(1);
        self::assertNotNull($article);
        self::assertSame(0, $article->version);

        $this->connection->execute('UPDATE articles SET version = version + 1 WHERE id = 1');

        $article->title = 'Stale write';
        $this->expectException(OptimisticLockException::class);
        $this->em->flush();
    }

    #[Test]
    public function softDeleteIsPortableAndHidesTheRow(): void
    {
        $this->insertRow('To delete', 'draft');
        $repo    = $this->em->getRepository(ArticleFixture::class);
        $article = $repo->find(1);
        self::assertNotNull($article);

        $this->em->remove($article);
        $this->em->flush();

        self::assertNotNull($this->column(1, 'deleted_at'));
        self::assertNotNull($article->deletedAt);
        self::assertNull($repo->find(1));
    }

    #[Test]
    public function forgedCursorCannotQueryArbitraryColumns(): void
    {
        $this->insertRow('One', 'draft');
        $this->insertRow('Two', 'draft');
        $repo = $this->em->getRepository(ArticleFixture::class);

        $first  = $repo->paginate(null, 1);
        $second = $repo->paginate(null, 1, $first->nextCursor);
        self::assertSame('Two', $second->items[0]->title);

        $this->expectException(InvalidCursorException::class);
        $repo->paginate(null, 10, CursorPage::encodeCursor(['id' => 0, 'status' => 'a']));
    }

    #[Test]
    public function getThrowsNotFoundWhileFindReturnsNull(): void
    {
        $repo = $this->em->getRepository(ArticleFixture::class);
        self::assertNull($repo->find(999));

        $this->expectException(\KaririCode\Contract\Exception\NotFound::class);
        $repo->get(999);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    protected function insertRow(string $title, string $status, ?string $deletedAt = null): void
    {
        $this->connection->execute(
            'INSERT INTO articles (title, status, deleted_at) VALUES (:t, :s, :d)',
            ['t' => $title, 's' => $status, 'd' => $deletedAt],
        );
    }

    protected function column(int $id, string $column): mixed
    {
        return $this->connection->fetchOne("SELECT {$column} FROM articles WHERE id = :id", ['id' => $id])[$column] ?? null;
    }

    /** @return list<array<string, mixed>> */
    private function updateStatements(): array
    {
        return array_values(array_filter(
            $this->log->all(),
            static fn(array $q): bool => str_starts_with($q['sql'], 'UPDATE'),
        ));
    }
}
