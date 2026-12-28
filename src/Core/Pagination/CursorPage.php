<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Pagination;

use KaririCode\ORM\Core\Hydration\TypeConverter\DateTimeImmutableConverter;
use KaririCode\ORM\Exception\InvalidCursorException;

// ── CursorPage ───────────────────────────────────────────────────────

/**
 * One page of keyset pagination: the items, whether more exist, and the
 * cursor of the next page, as AbstractRepository::paginate() returns it.
 *
 * The cursor is base64url JSON of the last row's key values; the next query
 * adds `key > :value` instead of an OFFSET, so deep pages cost the same as
 * the first. decodeCursor() accepts only a JSON object with string keys
 * (InvalidCursorException otherwise).
 *
 * Preconditions: clients can read and forge the cursor; callers accept
 * only the columns the server put in it (paginate() accepts only the id).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Pagination\CursorPage;
 *
 * $orderIds = [101, 102, 103];   // one row more than the limit was fetched
 * $page = CursorPage::fromOverfetch($orderIds, 2, fn (int $id): array => ['id' => $id]);
 *
 * assert($page->items === [101, 102] && $page->hasMore);
 * assert(CursorPage::decodeCursor($page->nextCursor) === ['id' => 102]);
 * ```
 *
 * References: ADR-008; SPEC-001 §9.1, §9.3.
 *
 * @template T of object
 *
 * @api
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
     * Encodes a map of column→value pairs into an opaque cursor string. A
     * date is encoded as the ORM stores it, so the next page compares it
     * with the column.
     *
     * @param array<string, mixed> $values
     */
    public static function encodeCursor(array $values): string
    {
        $dates  = new DateTimeImmutableConverter();
        $stored = array_map(static fn(mixed $value): mixed => $value instanceof \DateTimeInterface ? $dates->toDb($value) : $value, $values);

        return rtrim(strtr(
            string: base64_encode(json_encode($stored, JSON_THROW_ON_ERROR)),
            from: '+/',
            to: '-_',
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
            string: strtr(string: $cursor, from: '-_', to: '+/'),
            length: strlen($cursor) + (4 - strlen($cursor) % 4) % 4,
            pad_string: '=',
        );

        $json = base64_decode($padded, true);

        if ($json === false) {
            throw InvalidCursorException::malformed();
        }

        try {
            $data = json_decode(json: $json, associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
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
            $items = array_slice(array: $items, offset: 0, length: $limit);
        }

        return self::fromVisible(items: $items, limit: $limit, hasMore: $hasMore, cursorExtractor: $cursorExtractor);
    }

    /**
     * Construct a page after the caller has removed the lookahead row.
     *
     * @internal
     * @template TItem of object
     * @param list<TItem> $items
     * @param callable(TItem): array<string, mixed> $cursorExtractor
     * @return self<TItem>
     */
    public static function fromVisible(
        array $items,
        int $limit,
        bool $hasMore,
        callable $cursorExtractor,
    ): self {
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
