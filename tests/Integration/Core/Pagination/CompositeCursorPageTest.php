<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Pagination;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Pagination\CompositeCursorPage;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\MemoFixture;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── CompositeCursorPageTest ──────────────────────────────────────────

/** A list sorted by two columns, walked with a query of the caller's own (SPEC-001 §9.2). */
final class CompositeCursorPageTest extends TestCase
{
    private const array BY_STARS = [['column' => 'star_count', 'dir' => 'DESC'], ['column' => 'body', 'dir' => 'ASC']];

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        $this->connection->execute('CREATE TABLE rp_memos (body TEXT NOT NULL, star_count INTEGER NOT NULL)');
        $this->connection->execute("INSERT INTO rp_memos VALUES ('e', 1), ('b', 3), ('d', 1), ('a', 3), ('c', 3)");
    }

    #[Test]
    #[TestWith([1, ['a', 'b', 'c', 'd', 'e']])]
    #[TestWith([2, ['ab', 'cd', 'e']])]
    #[TestWith([4, ['abcd', 'e']])]
    #[TestWith([5, ['abcde']])]
    #[TestWith([9, ['abcde']])]
    public function eachPageStartsAfterTheLastRowOfTheOneBefore(int $limit, mixed $expected): void
    {
        $pages  = [];
        $cursor = null;
        do {
            $page    = $this->page($limit, $cursor);
            $pages[] = implode('', array_map(static fn(MemoFixture $memo): string => $memo->body, $page->items));
            $cursor  = $page->nextCursor;
            self::assertSame($cursor !== null, $page->hasNextPage);
            self::assertSame(self::BY_STARS, $page->orderBy);
        } while ($cursor !== null);

        self::assertSame($expected, $pages);
    }

    #[Test]
    public function aDateIsComparedAsTheOrmStoresIt(): void
    {
        $cursor = CompositeCursorPage::encodeCursor(['placed_at' => new \DateTimeImmutable('2026-01-15 09:00:00.25', new \DateTimeZone('-03:00')), 'id' => 7]);

        self::assertSame(['placed_at' => '2026-01-15 12:00:00.250000', 'id' => 7], CompositeCursorPage::decodeCursor($cursor));
    }

    /** @return CompositeCursorPage<MemoFixture> */
    private function page(int $limit, ?string $cursor): CompositeCursorPage
    {
        $where = CompositeCursorPage::buildWhereFragment($cursor === null ? [] : CompositeCursorPage::decodeCursor($cursor), self::BY_STARS);
        $rows  = $this->connection->fetchAll(
            "SELECT body, star_count FROM rp_memos WHERE {$where['sql']} ORDER BY star_count DESC, body ASC LIMIT " . ($limit + 1),
            $where['bindings'],
        );
        $memos = array_map(static function (array $row): MemoFixture {
            self::assertIsString($row['body']);
            self::assertIsInt($row['star_count']);

            return new MemoFixture($row['body'], $row['star_count']);
        }, $rows);

        return CompositeCursorPage::fromOverfetch($memos, $limit, self::BY_STARS, static fn(MemoFixture $memo): array => ['star_count' => $memo->starCount, 'body' => $memo->body]);
    }
}
