<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Pagination;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Pagination\CompositeCursorPage;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

// ── CursorWalkTest ───────────────────────────────────────────────────

/**
 * Generated rows, many with equal values, sorted by some of their columns in
 * any direction (Specification 4.11.0 §19.3): the pages put together are the
 * list, each row once and in its place. CompositeCursorPageTest has the
 * examples.
 */
#[CoversClass(CompositeCursorPage::class)]
final class CursorWalkTest extends TestCase
{
    private const int LISTS = 40;

    private Randomizer $random;
    private Connection $connection;

    #[Test]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    public function thePagesPutTogetherAreTheList(int $seed): void
    {
        $this->random = new Randomizer(new Mt19937($seed));
        for ($list = 1; $list <= self::LISTS; ++$list) {
            $this->fillTable($this->random->getInt(1, 35));
            $orderBy = $this->anyOrder();
            $limit   = $this->random->getInt(1, 9);
            $said    = "seed {$seed}, list {$list}, " . self::sqlOf($orderBy) . ", pages of {$limit}";

            $walked = [];
            $cursor = [];
            do {
                $page = $this->page($cursor, $orderBy, $limit);
                array_push($walked, ...$page);
                $cursor = $page === [] ? [] : CompositeCursorPage::decodeCursor(CompositeCursorPage::encodeCursor($page[count($page) - 1]));
            } while (count($page) === $limit && count($walked) <= 35);

            self::assertSame($this->page([], $orderBy, 99), $walked, $said);
        }
    }

    private function fillTable(int $rows): void
    {
        $this->connection = Databases::sqlite();
        $this->connection->execute('CREATE TABLE scores (id INTEGER PRIMARY KEY, points INTEGER NOT NULL, ratio REAL NOT NULL, name TEXT NOT NULL)');
        for ($id = 1; $id <= $rows; ++$id) {
            $this->connection->execute('INSERT INTO scores VALUES (:id, :points, :ratio, :name)', [
                'id'     => $id,
                'points' => $this->random->getInt(-2, 2),
                'ratio'  => $this->random->getInt(-2, 2) / 3,
                'name'   => ['', "o'clock", 'Ágata', 'ágata', "a\nb", '10', '9'][$this->random->getInt(0, 6)],
            ]);
        }
    }

    /** @return list<array{column: string, dir: 'ASC'|'DESC'}> of one to four columns, unique together as the id is among them */
    private function anyOrder(): array
    {
        $others = $this->random->shuffleArray(['points', 'ratio', 'name']);

        return array_map(
            fn(string $column): array => ['column' => $column, 'dir' => $this->random->getInt(0, 1) === 1 ? 'ASC' : 'DESC'],
            [...array_slice($others, 0, $this->random->getInt(0, 3)), 'id'],
        );
    }

    /**
     * @param array<string, mixed> $cursor
     * @param list<array{column: string, dir: 'ASC'|'DESC'}> $orderBy
     * @return list<array<string, mixed>>
     */
    private function page(array $cursor, array $orderBy, int $limit): array
    {
        $where = CompositeCursorPage::buildWhereFragment($cursor, $orderBy);

        return $this->connection->fetchAll("SELECT * FROM scores WHERE {$where['sql']} ORDER BY " . self::sqlOf($orderBy) . " LIMIT {$limit}", $where['bindings']);
    }

    /** @param list<array{column: string, dir: 'ASC'|'DESC'}> $orderBy */
    private static function sqlOf(array $orderBy): string
    {
        return implode(', ', array_map(static fn(array $sort): string => "{$sort['column']} {$sort['dir']}", $orderBy));
    }
}
