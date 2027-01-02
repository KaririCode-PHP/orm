<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\ReadModel;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\CursorRequiresOrderByException;
use KaririCode\ORM\Exception\QueryDefinitionException;
use KaririCode\ORM\Exception\UnsafeQueryException;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Pagination\CursorPage;
use KaririCode\ORM\Core\ReadModel\ReadModelHydrator;
use KaririCode\ORM\Core\ReadModel\ReadModelQuery;
use KaririCode\ORM\Tests\Integration\Core\ReadModel\Fixture\CountedView;
use KaririCode\ORM\Tests\Integration\Core\ReadModel\Fixture\RecordingQueryCache;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ReadModelQuerySqliteTest ─────────────────────────────────────────

/** The SQL ReadModelQuery writes, its cache and its cursor, on SQLite in memory. */
final class ReadModelQuerySqliteTest extends TestCase
{
    private InMemoryQueryLogger $log;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = Databases::sqlite($this->log);
        $this->connection->execute('CREATE TABLE rm_articles (id INTEGER PRIMARY KEY, title TEXT NOT NULL, author_id INTEGER NOT NULL)');
        $this->connection->execute('CREATE TABLE rm_authors (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $this->connection->execute("INSERT INTO rm_authors (id, name) VALUES (1, 'Ana'), (2, 'Rui')");
        $this->connection->execute("INSERT INTO rm_articles (id, title, author_id) VALUES (1, 'A', 1), (2, 'B', 1), (3, 'A', 2), (4, 'C', 2)");
        $this->log->reset();
    }

    #[Test]
    public function everyClauseInItsPlace(): void
    {
        $views = $this->query()
            ->select('a.id, a.title')
            ->from('rm_articles a')
            ->join('JOIN rm_authors w ON w.id = a.author_id')
            ->join('LEFT JOIN rm_authors w2 ON w2.id = a.author_id')
            ->where('w.name = :name', ['name' => 'Ana'])
            ->orWhere('a.id = :id', ['id' => 4])
            ->groupBy('a.id, a.title')
            ->having('COUNT(*) >= 1')
            ->orderBy('a.id DESC')
            ->limit(2)
            ->offset(1)
            ->get();

        self::assertSame([
            'SELECT a.id, a.title FROM rm_articles a JOIN rm_authors w ON w.id = a.author_id LEFT JOIN rm_authors w2 ON w2.id = a.author_id'
            . ' WHERE (w.name = :name) OR (a.id = :id) GROUP BY a.id, a.title HAVING COUNT(*) >= 1 ORDER BY a.id DESC LIMIT 2 OFFSET 1',
            ['name' => 'Ana', 'id' => 4],
        ], $this->lastStatement());
        self::assertSame([2, 1], array_map(static fn(CountedView $v): int => $v->id, $views));
    }

    #[Test]
    public function countKeepsTheConditionsAndDropsOrderAndPaging(): void
    {
        $count = $this->query()->from('rm_articles')->where('title = :t', ['t' => 'A'])->orderBy('id')->limit(1)->offset(1)->count();

        self::assertSame(2, $count);
        self::assertSame(['SELECT COUNT(*) AS cnt FROM rm_articles WHERE (title = :t)', ['t' => 'A']], $this->lastStatement());
    }

    /** Until 8.3.0 the second branch of the OR stood beside the author's condition, and read the rows of another. */
    #[Group('fail-closed')]
    #[Test]
    public function anOrInsideAConditionDoesNotLeaveTheOthers(): void
    {
        $query = $this->query()->from('rm_articles')->where('author_id = :a', ['a' => 1])->where("title = 'B' OR title = 'C'")->orderBy('id');

        self::assertSame([2], array_map(static fn(CountedView $view): int => $view->id, $query->get()));
        self::assertSame(1, $query->count());
        self::assertSame([2], array_map(static fn(CountedView $view): int => $view->id, $query->cursorPaginate(10)->items));
    }

    #[Test]
    public function firstReadsOneRowOrNothing(): void
    {
        $first = $this->query()->from('rm_articles')->orderBy('id DESC')->first();

        self::assertSame(4, $first?->id);
        self::assertSame(['SELECT * FROM rm_articles ORDER BY id DESC LIMIT 1', []], $this->lastStatement());
        self::assertNull($this->query()->from('rm_articles')->where('id = 0')->first());
    }

    #[Test]
    public function aCachedQueryIsReadOnceUntilInvalidated(): void
    {
        $cache = new RecordingQueryCache();
        $query = $this->query($cache)->from('rm_articles')->where('title = :t', ['t' => 'A'])->withCache(90, 'articles');

        self::assertCount(2, $query->get());
        self::assertCount(2, $query->get());
        self::assertCount(1, $this->log->all(), 'the second read is served by the cache');
        self::assertCount(1, $cache->writes);
        [$key, $ttl] = $cache->writes[0];
        self::assertSame(90, $ttl);
        self::assertMatchesRegularExpression('/^articles:[0-9a-f]{64}$/', $key);

        $query->invalidateCache();
        self::assertSame([$key], $cache->deletes);
        $query->get();
        self::assertCount(2, $this->log->all());
    }

    /** Rows read there can be those of one tenant (row-level security) or uncommitted; the key tells neither. */
    #[Test]
    #[Group('fail-closed')]
    public function aTransactionNeitherReadsNorFillsTheCache(): void
    {
        $cache = new RecordingQueryCache();
        $query = $this->query($cache)->from('rm_articles')->where('title = :t', ['t' => 'A'])->withCache(90, 'articles');

        $this->connection->beginTransaction();
        $this->connection->execute("UPDATE rm_articles SET title = 'A'");
        self::assertCount(4, $query->get());
        $this->connection->rollBack();
        self::assertSame([], $cache->writes, 'uncommitted rows stay out of the cache');

        self::assertCount(2, $query->get());
        $this->connection->beginTransaction();
        $this->connection->execute("UPDATE rm_articles SET title = 'A'");
        self::assertCount(4, $query->get(), 'the cached rows do not answer inside a transaction');
        $this->connection->rollBack();
        self::assertCount(2, $query->get());
        self::assertCount(1, $cache->writes);
    }

    #[Test]
    public function withoutWithCacheNothingIsCached(): void
    {
        $cache = new RecordingQueryCache();
        $query = $this->query($cache)->from('rm_articles');

        $query->get();
        $query->get();

        self::assertCount(2, $this->log->all());
        self::assertSame([], $cache->writes);
    }

    #[Test]
    public function theCacheTagDefaultsToTheReadModelClass(): void
    {
        $cache = new RecordingQueryCache();
        $this->query($cache)->from('rm_articles')->withCache()->get();

        self::assertSame(60, $cache->writes[0][1] ?? null);
        self::assertStringStartsWith(CountedView::class . ':', $cache->writes[0][0] ?? '');
    }

    #[Test]
    public function theCursorOverfetchesOneRowAndSkipsAStaticFirstProperty(): void
    {
        $query = $this->query()->from('rm_articles')->orderBy('id ASC');

        $first = $query->cursorPaginate(2);
        self::assertSame(['SELECT * FROM rm_articles ORDER BY id ASC LIMIT 3', []], $this->lastStatement());
        self::assertSame(['id' => 2], CursorPage::decodeCursor((string) $first->nextCursor));

        $second = $query->cursorPaginate(2, $first->nextCursor);
        self::assertSame([3, 4], array_map(static fn(CountedView $v): int => $v->id, $second->items));
    }

    #[Test]
    public function aQualifiedOrderByTakesItsValueFromEitherCursorKey(): void
    {
        $query = $this->query()->select('a.id, a.title')->from('rm_articles a')->orderBy('a.id desc');

        $bare      = $query->cursorPaginate(5, CursorPage::encodeCursor(['id' => 3]));
        $qualified = $query->cursorPaginate(5, CursorPage::encodeCursor(['a.id' => 2]));

        self::assertSame([2, 1], array_map(static fn(CountedView $v): int => $v->id, $bare->items));
        self::assertSame([1], array_map(static fn(CountedView $v): int => $v->id, $qualified->items));
    }

    /** @return iterable<string, array{string}> */
    public static function computedOrderings(): iterable
    {
        yield 'an expression' => ['LOWER(title) ASC'];
        yield 'a trailing clause' => ['id ASC NULLS LAST'];
    }

    #[DataProvider('computedOrderings')]
    #[Test]
    public function aComputedOrderByGivesTheCursorNoColumn(string $orderBy): void
    {
        $this->expectException(QueryDefinitionException::class);
        $this->query()->from('rm_articles')->orderBy($orderBy)->cursorPaginate(2, CursorPage::encodeCursor(['id' => 1]));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function orderingsNoCursorFollows(): iterable
    {
        yield 'an expression' => ['id, title', ['LOWER(title)', 'id']];
        yield 'a collation' => ['id, title', ['title COLLATE NOCASE DESC', 'id']];
        yield 'an aggregate' => ['title, COUNT(*) AS n, MIN(id) AS id', ['n DESC', 'title']];
        yield 'an aggregate without AS' => ['title, COUNT(*) n, MIN(id) AS id', ['n DESC', 'title']];
        yield 'an aggregate with the name of a column' => ['title, MAX(author_id) AS "author_id", MIN(id) AS id', ['author_id', 'title']];
        yield 'an arithmetic alias' => ['title, id, id + author_id AS rank', ['rank', 'id']];
    }

    /**
     * The pages followed the column after it alone, so rows came twice or never.
     *
     * @param list<string> $orderBys
     */
    #[DataProvider('orderingsNoCursorFollows')]
    #[Test]
    #[Group('fail-closed')]
    public function aCursorIsRefusedWhenAnExpressionComesBeforeAColumn(string $select, array $orderBys): void
    {
        $query = $this->query()->select($select)->from('rm_articles')->groupBy('title');
        foreach ($orderBys as $orderBy) {
            $query = $query->orderBy($orderBy);
        }

        $this->expectException(CursorRequiresOrderByException::class);
        $this->expectExceptionMessage('before a column');
        $query->cursorPaginate(2, CursorPage::encodeCursor(['title' => 'A', 'id' => 1, 'author_id' => 1, 'n' => 1, 'rank' => 1]));
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> */
    public static function orderingsACursorFollows(): iterable
    {
        yield 'an expression after the key' => ['id, title', ['id', 'LOWER(title)'], []];
        yield 'an alias of the column itself' => ['DISTINCT a.id AS id, a.title AS title', ['id', 'title'], []];
        yield 'an expression whose columns the caller names' => ['id, title', ['LOWER(title)', 'id'], ['id']];
        yield 'a column beside an aggregate' => ['a.id, a.title, COUNT(*) AS n', ['a.id', 'n'], []];
    }

    /**
     * @param list<string> $orderBys
     * @param list<string> $cursorColumns
     */
    #[DataProvider('orderingsACursorFollows')]
    #[Test]
    public function aCursorFollowsTheColumnsBeforeAnExpression(string $select, array $orderBys, array $cursorColumns): void
    {
        $query = $this->query()->select($select)->from('rm_articles a')->groupBy('a.id, a.title');
        foreach ($orderBys as $orderBy) {
            $query = $query->orderBy($orderBy);
        }
        $page = $query->cursorPaginate(5, CursorPage::encodeCursor(['id' => 2, 'title' => 'B']), cursorColumns: $cursorColumns);

        self::assertSame([3, 4], array_map(static fn(CountedView $v): int => $v->id, $page->items));
    }

    /** Both conditions compared with the second value. */
    #[Test]
    #[Group('fail-closed')]
    public function oneNameForTwoValuesIsRefused(): void
    {
        $query = $this->query()->from('rm_articles')->where('title = :v', ['v' => 'A']);
        self::assertCount(2, $query->where('title = :v', ['v' => 'A'])->get());

        $this->expectException(UnsafeQueryException::class);
        $query->orWhere('title = :v', ['v' => 'B']);
    }

    /** @return iterable<string, array{\Closure}> */
    public static function steps(): iterable
    {
        yield 'from'      => [static fn(ReadModelQuery $q): ReadModelQuery => $q->from('rm_articles r')];
        yield 'select'    => [static fn(ReadModelQuery $q): ReadModelQuery => $q->select('id, title')];
        yield 'join'      => [static fn(ReadModelQuery $q): ReadModelQuery => $q->join('JOIN rm_authors w ON w.id = rm_articles.author_id')];
        yield 'where'     => [static fn(ReadModelQuery $q): ReadModelQuery => $q->where('id > 0')];
        yield 'orWhere'   => [static fn(ReadModelQuery $q): ReadModelQuery => $q->orWhere('id > 0')];
        yield 'orderBy'   => [static fn(ReadModelQuery $q): ReadModelQuery => $q->orderBy('id')];
        yield 'groupBy'   => [static fn(ReadModelQuery $q): ReadModelQuery => $q->groupBy('id, title')];
        yield 'having'    => [static fn(ReadModelQuery $q): ReadModelQuery => $q->groupBy('id, title')->having('COUNT(*) > 0')];
        yield 'limit'     => [static fn(ReadModelQuery $q): ReadModelQuery => $q->limit(1)];
        yield 'offset'    => [static fn(ReadModelQuery $q): ReadModelQuery => $q->limit(9)->offset(1)];
    }

    /** @param \Closure(ReadModelQuery<CountedView>): ReadModelQuery<CountedView> $step */
    #[DataProvider('steps')]
    #[Test]
    public function everyStepReturnsANewQuery(\Closure $step): void
    {
        $original = $this->query()->from('rm_articles');
        $changed  = $step($original);

        $original->get();
        $changed->get();

        self::assertNotSame($original, $changed);
        self::assertSame('SELECT * FROM rm_articles', $this->log->all()[0]['sql'] ?? null);
        self::assertNotSame('SELECT * FROM rm_articles', $this->log->all()[1]['sql'] ?? null);
    }

    /** @return ReadModelQuery<CountedView> */
    private function query(?RecordingQueryCache $cache = null): ReadModelQuery
    {
        return new ReadModelQuery(CountedView::class, $this->connection, new ReadModelHydrator(), $cache);
    }

    /** @return array{string, array<int|string, mixed>}|null */
    private function lastStatement(): ?array
    {
        $all  = $this->log->all();
        $last = $all[array_key_last($all) ?? 0] ?? null;

        return $last === null ? null : [$last['sql'], $last['bindings']];
    }

    /** With groupBy() the statement gave one number for each group, and count() returned the first. */
    #[Test]
    public function countIsTheNumberOfRowsThatGetReads(): void
    {
        $titles = $this->query()->select('title, COUNT(*) AS n')->from('rm_articles')->groupBy('title');

        self::assertSame(3, $titles->count());
        self::assertSame(1, $titles->having('n > 1')->count(), 'an alias of the select is known');
        self::assertSame(0, $titles->having('n > 9')->count());
        self::assertSame(2, $titles->where('author_id = :a', ['a' => 2])->orderBy('title')->limit(1)->count());
        self::assertSame(3, $this->query()->select('distinct title')->from('rm_articles')->count());
        self::assertSame(0, $this->query()->select('title')->from('rm_articles')->where('1 = 0')->groupBy('title')->count());
    }
}
