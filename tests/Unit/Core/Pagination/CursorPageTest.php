<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Pagination;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Exception\InvalidCursorException;
use KaririCode\ORM\Core\Pagination\CursorPage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── CursorPageTest ───────────────────────────────────────────────────

final class CursorPageTest extends TestCase
{
    #[Test]
    public function encodeAndDecodeCursorRoundTrip(): void
    {
        $values = ['id' => 'abc-123', 'created_at' => '2026-01-01'];

        $encoded = CursorPage::encodeCursor($values);
        $decoded = CursorPage::decodeCursor($encoded);

        self::assertSame($values, $decoded);
    }

    #[Test]
    public function encodedCursorContainsNoSpecialChars(): void
    {
        $encoded = CursorPage::encodeCursor(['id' => 'test']);

        // base64url must only contain A-Z a-z 0-9 - _
        self::assertMatchesRegularExpression('/^[A-Za-z0-9\-_]+$/', $encoded);
    }

    #[Test]
    #[Group('fail-closed')]
    public function decodeThrowsOnMalformedCursor(): void
    {
        $this->expectException(InvalidCursorException::class);
        $this->expectExceptionCode(5230);

        CursorPage::decodeCursor('!!!invalid!!!');
    }

    #[Test]
    public function fromOverfetchWithMoreItems(): void
    {
        $entities = $this->makeEntities(6);  // limit=5, overfetch 6

        $page = CursorPage::fromOverfetch(
            items: $entities,
            limit: 5,
            cursorExtractor: fn($e) => ['id' => spl_object_id($e)],
        );

        self::assertCount(5, $page->items);
        self::assertTrue($page->hasMore);
        self::assertNotNull($page->nextCursor);
        self::assertSame(5, $page->limit);
    }

    #[Test]
    public function fromOverfetchWithExactItems(): void
    {
        $entities = $this->makeEntities(5);  // limit=5, no extra

        $page = CursorPage::fromOverfetch(
            items: $entities,
            limit: 5,
            cursorExtractor: fn($e) => ['id' => spl_object_id($e)],
        );

        self::assertCount(5, $page->items);
        self::assertFalse($page->hasMore);
        self::assertNull($page->nextCursor);
    }

    #[Test]
    public function fromOverfetchWithEmptyResult(): void
    {
        $page = CursorPage::fromOverfetch(
            items: [],
            limit: 10,
            cursorExtractor: fn($e) => [],
        );

        self::assertCount(0, $page->items);
        self::assertFalse($page->hasMore);
        self::assertNull($page->nextCursor);
    }

    /** @return list<Entity> */
    private function makeEntities(int $count): array
    {
        $entities = [];
        for ($i = 0; $i < $count; $i++) {
            $entities[] = new class implements Entity {};
        }
        return $entities;
    }
}
