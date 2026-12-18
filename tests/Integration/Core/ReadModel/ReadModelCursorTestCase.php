<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\ReadModel;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\InvalidCursorException;
use KaririCode\ORM\Core\Pagination\CursorPage;
use KaririCode\ORM\Core\ReadModel\ReadModelHydrator;
use KaririCode\ORM\Core\ReadModel\ReadModelQuery;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ReadModelCursorTestCase ──────────────────────────────────────────

/** Read-model cursor pagination, run unchanged on every supported database. */
abstract class ReadModelCursorTestCase extends TestCase
{
    /** @var ReadModelQuery<ArticleView> */
    private ReadModelQuery $query;

    abstract protected function connect(): Connection;

    /** @return list<string> DDL creating an empty `rm_articles` (id, title) table */
    abstract protected function schema(): array;

    protected function setUp(): void
    {
        $connection = $this->connect();
        foreach ($this->schema() as $ddl) {
            $connection->execute($ddl);
        }
        foreach (['A', 'B', 'A', 'C'] as $i => $title) {
            $connection->execute('INSERT INTO rm_articles (id, title) VALUES (:id, :t)', ['id' => $i + 1, 't' => $title]);
        }

        $this->query = (new ReadModelQuery(ArticleView::class, $connection, new ReadModelHydrator()))
            ->from('rm_articles');
    }

    #[Test]
    public function cursorWalksPagesInOrder(): void
    {
        $query  = $this->query->orderBy('id ASC');
        $first  = $query->cursorPaginate(2);
        $second = $query->cursorPaginate(2, $first->nextCursor);

        self::assertSame([1, 2], $this->ids($first->items));
        self::assertSame([3, 4], $this->ids($second->items));
    }

    #[Test]
    public function cursorStillAppliesWhenUserConditionsUseOr(): void
    {
        $query = $this->query->orderBy('id ASC')
            ->where('title = :t1', ['t1' => 'A'])
            ->orWhere('title = :t2', ['t2' => 'C']);

        $first  = $query->cursorPaginate(1);
        $second = $query->cursorPaginate(5, $first->nextCursor);

        self::assertSame([3, 4], $this->ids($second->items));
    }

    #[Test]
    public function compositeDescendingCursorVisitsEveryRowExactlyOnce(): void
    {
        $query     = $this->query->orderBy('title DESC')->orderBy('id ASC');
        $extractor = static fn(ArticleView $v): array => ['title' => $v->title, 'id' => $v->id];

        $seen   = [];
        $cursor = null;
        do {
            $page   = $query->cursorPaginate(2, $cursor, $extractor);
            $seen   = [...$seen, ...$this->ids($page->items)];
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        self::assertSame([4, 2, 1, 3], $seen);   // C, B, A(1), A(3)
    }

    #[Test]
    public function cursorWithoutTheOrderByColumnIsRejected(): void
    {
        $this->expectException(InvalidCursorException::class);
        $this->query->orderBy('id ASC')->cursorPaginate(2, CursorPage::encodeCursor(['title' => 'A']));
    }

    /**
     * @param list<ArticleView> $items
     * @return list<int>
     */
    private function ids(array $items): array
    {
        return array_map(static fn(ArticleView $v): int => $v->id, $items);
    }
}
