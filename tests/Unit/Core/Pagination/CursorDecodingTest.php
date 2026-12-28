<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Pagination;

use KaririCode\ORM\Exception\InvalidCursorException;
use KaririCode\ORM\Core\Pagination\CompositeCursorPage;
use KaririCode\ORM\Core\Pagination\CursorPage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── CursorDecodingTest ───────────────────────────────────────────────

/** A cursor decodes to a column→value map or not at all. */
final class CursorDecodingTest extends TestCase
{
    /** @return iterable<string, array{string}> base64url JSON that is not a column map */
    public static function notAMap(): iterable
    {
        yield 'scalar' => [self::encode('123')];
        yield 'string' => [self::encode('"id"')];
        yield 'list' => [self::encode('[1,2]')];
        yield 'numeric keys' => [self::encode('{"0":1,"id":2}')];
        yield 'not json' => [self::encode('{id')];
        yield 'not base64' => ['%%%'];
    }

    #[DataProvider('notAMap')]
    #[Test]
    #[Group('fail-closed')]
    public function cursorPageRefusesAnythingButAMap(string $cursor): void
    {
        $this->expectException(InvalidCursorException::class);
        CursorPage::decodeCursor($cursor);
    }

    #[DataProvider('notAMap')]
    #[Test]
    public function compositeCursorPageReadsNothingFromIt(string $cursor): void
    {
        self::assertSame([], CompositeCursorPage::decodeCursor($cursor));
    }

    #[Test]
    public function mapsRoundTrip(): void
    {
        $values = ['created_at' => '2026-01-01 00:00:00', 'id' => 7];

        self::assertSame($values, CursorPage::decodeCursor(CursorPage::encodeCursor($values)));
        self::assertSame($values, CompositeCursorPage::decodeCursor(CompositeCursorPage::encodeCursor($values)));
    }

    private static function encode(string $json): string
    {
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }
}
