<?php

declare(strict_types=1);

namespace KaririCode\ORM\Pagination;

use KaririCode\ORM\Exception\InvalidCursorException;

// ── CursorPage ───────────────────────────────────────────────────────

/**
 * Result page for cursor-based (keyset) pagination.
 *
 * Cursor pagination avoids the O(offset) performance degradation of
 * LIMIT/OFFSET on large datasets. The cursor encodes the last-seen value
 * of the ORDER BY column(s) — the next page query adds a WHERE clause
 * using that value instead of OFFSET.
 *
 * The cursor is base64url-encoded JSON to be opaque to API consumers.
 * Never expose raw column values in cursors.
 *
 * @template T of object
 */
final class CursorPage
{
    /**
     * @param list<T>     $items
     * @param int         $limit        the requested page size
     * @param bool        $hasMore      true if there are more rows beyond this page
     * @param string|null $nextCursor   encoded cursor for the next page, null if no more
     * @param int|null    $total        total count — null if not requested (expensive)
     */
    public function __construct(
        public readonly array   $items,
        public readonly int     $limit,
        public readonly bool    $hasMore,
        public readonly ?string $nextCursor,
        public readonly ?int    $total = null,
    ) {}

    // ── Cursor Encoding ──────────────────────────────────────────────────

    /**
     * Encodes a map of column→value pairs into an opaque cursor string.
     *
     * @param array<string, mixed> $values
     */
    public static function encodeCursor(array $values): string
    {
        return rtrim(strtr(
            base64_encode(json_encode($values, JSON_THROW_ON_ERROR)),
            '+/',
            '-_',
        ), '=');
    }

    /**
     * Decodes a cursor string back to its column→value map.
     *
     * @return array<string, mixed>
     */
    public static function decodeCursor(string $cursor): array
    {
        $padded = str_pad(
            strtr($cursor, '-_', '+/'),
            strlen($cursor) + (4 - strlen($cursor) % 4) % 4,
            '=',
        );

        $json = base64_decode($padded, true);

        if ($json === false) {
            throw InvalidCursorException::malformed();
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw InvalidCursorException::malformed();
        }

        // A cursor is a column→value map: a JSON scalar, a list or numeric keys
        // are refused here instead of reaching the keyset predicate.
        if (!is_array($data)) {
            throw InvalidCursorException::malformed();
        }

        foreach (array_keys($data) as $column) {
            if (!is_string($column)) {
                throw InvalidCursorException::malformed();
            }
        }

        return self::stringKeyed($data);
    }

    // ── Factory ──────────────────────────────────────────────────────────

    /**
     * Builds a CursorPage from a raw over-fetched result set.
     *
     * Fetches $limit + 1 rows — if more than $limit exist, hasMore is true
     * and the extra item is stripped before returning.
     *
     * @template TItem of object
     * @param list<TItem>                            $items           $limit + 1 items fetched
     * @param int                                $limit
     * @param callable(TItem): array<string, mixed>  $cursorExtractor returns cursor fields from an item
     * @return self<TItem>
     */
    public static function fromOverfetch(
        array    $items,
        int      $limit,
        callable $cursorExtractor,
    ): self {
        $hasMore = count($items) > $limit;

        if ($hasMore) {
            $items = array_slice($items, 0, $limit);
        }

        $nextCursor = ($hasMore && $items !== [])
            ? self::encodeCursor($cursorExtractor($items[array_key_last($items)]))
            : null;

        return new self(
            items: $items,
            limit: $limit,
            hasMore: $hasMore,
            nextCursor: $nextCursor,
        );
    }

    /**
     * The decoded map under string keys (every key was checked to be one).
     *
     * @param array<mixed> $data
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $data): array
    {
        return array_combine(
            array_map(static fn(int|string $column): string => (string) $column, array_keys($data)),
            array_values($data),
        );
    }
}
