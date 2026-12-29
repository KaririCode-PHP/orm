<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Pagination;

use KaririCode\ORM\Exception\InvalidCursorException;
use KaririCode\ORM\Core\Pagination\CompositeCursorPage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CompositeCursorFragmentTest extends TestCase
{
    #[Test]
    public function everyPlaceholderIsUniqueAndDirectionIsHonoured(): void
    {
        $fragment = CompositeCursorPage::buildWhereFragment(
            ['n.created_at' => '2026-01-01', 'n.id' => 5],
            [['column' => 'n.created_at', 'dir' => 'DESC'], ['column' => 'n.id', 'dir' => 'ASC']],
        );

        self::assertSame(
            '((n.created_at < :__cp_0_0) OR (n.created_at = :__cp_1_0 AND n.id > :__cp_1_1))',
            $fragment['sql'],
        );
        preg_match_all('/:(\w+)/', $fragment['sql'], $m);
        self::assertSame($m[1], array_unique($m[1]), 'MySQL native prepares reject repeated placeholders');
        self::assertSame(array_keys($fragment['bindings']), $m[1]);
    }

    #[Test]
    #[Group('fail-closed')]
    public function cursorMissingAnOrderByColumnIsRejected(): void
    {
        $this->expectException(InvalidCursorException::class);
        CompositeCursorPage::buildWhereFragment(
            ['id' => 5],
            [['column' => 'created_at', 'dir' => 'DESC'], ['column' => 'id', 'dir' => 'ASC']],
        );
    }

    #[Test]
    #[Group('fail-closed')]
    public function aDecodedCursorWithTooFewValuesIsRejected(): void
    {
        $cursor = CompositeCursorPage::encodeCursor(['created_at' => '2026-01-01']);

        $this->expectException(InvalidCursorException::class);
        CompositeCursorPage::buildWhereFragment(
            CompositeCursorPage::decodeCursor($cursor),
            [['column' => 'created_at', 'dir' => 'DESC'], ['column' => 'id', 'dir' => 'ASC']],
        );
    }

    #[Test]
    #[Group('fail-closed')]
    #[TestWith([[1, 2]])]
    #[TestWith([['gt' => 0]])]
    #[TestWith([[]])]
    public function aNestedValueForAnOrderByColumnIsRejected(mixed $forged): void
    {
        $cursor = CompositeCursorPage::encodeCursor(['title' => 'A', 'id' => $forged]);

        $this->expectException(InvalidCursorException::class);
        $this->expectExceptionCode(5230);
        CompositeCursorPage::buildWhereFragment(
            CompositeCursorPage::decodeCursor($cursor),
            [['column' => 'title', 'dir' => 'DESC'], ['column' => 'id', 'dir' => 'ASC']],
        );
    }

    #[Test]
    public function aValueOutsideTheOrderByNeverReachesTheQuery(): void
    {
        $cursor = CompositeCursorPage::encodeCursor(['id' => 5, 'password_hash' => 'x', 'tags' => ['a'], 'total' => ['cents' => 10]]);

        self::assertSame(
            ['sql' => '((id > :__cp_0_0))', 'bindings' => ['__cp_0_0' => 5]],
            CompositeCursorPage::buildWhereFragment(
                CompositeCursorPage::decodeCursor($cursor),
                [['column' => 'id', 'dir' => 'ASC']],
            ),
        );
    }
}
