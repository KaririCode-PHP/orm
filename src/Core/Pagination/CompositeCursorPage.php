<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Pagination;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Exception\InvalidCursorException;

// ── CompositeCursorPage ──────────────────────────────────────────────

/**
 * Keyset page over a sort key of several columns, and the cursor codec and
 * WHERE builder ReadModelQuery::cursorPaginate() uses.
 *
 * buildWhereFragment() expands the cursor into the portable form, because
 * SQLite lacks row values: for ORDER BY a DESC, b ASC it is
 * `(a < :c0) OR (a = :c1 AND b > :c2)`, with a distinct placeholder per
 * occurrence (MySQL native prepares reject repeated names). fromOverfetch()
 * takes limit + 1 rows, keeps limit, and encodes the last row's sort values
 * as the next cursor.
 *
 * Preconditions: the cursor is base64url JSON, readable and forgeable by
 * clients: only its values are used, always bound, and the columns come
 * from the server's orderBy. decodeCursor() throws InvalidCursorException
 * for anything but a map of columns with at least one value, and
 * buildWhereFragment() throws it when an orderBy column has no value or a
 * nested one. Values of other columns are ignored.
 * The orderBy columns are NOT NULL and together unique: no row compares as
 * after a NULL, so a page that ends in one would be the last, and rows
 * with equal values can be left out between two pages. SQLite compares
 * dates as text: there a date column must hold them as the ORM writes
 * them (Y-m-d H:i:s.u, in UTC), or rows are left out or repeated.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Pagination\CompositeCursorPage;
 *
 * $rows = [['total' => 90, 'id' => 4], ['total' => 90, 'id' => 9], ['total' => 50, 'id' => 2]];
 * $order = [['column' => 'total', 'dir' => 'DESC'], ['column' => 'id', 'dir' => 'ASC']];
 * $page = CompositeCursorPage::fromOverfetch($rows, 2, $order, fn (array $row): array => $row);
 *
 * assert($page->hasNextPage && count($page->items) === 2);
 * $after = CompositeCursorPage::decodeCursor($page->nextCursor);
 * assert(CompositeCursorPage::buildWhereFragment($after, $order)['sql']
 *     === '((total < :__cp_0_0) OR (total = :__cp_1_0 AND id > :__cp_1_1))');
 * ```
 *
 * References: ADR-008; SPEC-001 §9.2, §9.3.
 *
 * @template T of Entity
 *
 * @api
 */
final class CompositeCursorPage
{
    /**
     * @param list<T>                                          $items
     * @param list<array{column: string, dir: 'ASC'|'DESC'}>  $orderBy
     */
    private function __construct(
        public readonly array   $items,
        public readonly bool    $hasNextPage,
        public readonly ?string $nextCursor,
        public readonly array   $orderBy,
    ) {}

    // ── Factory ──────────────────────────────────────────────────────────

    /**
     * Builds a page from an over-fetched result set (limit + 1 rows).
     *
     * @template E of Entity
     * @param  list<E>                                        $items           over-fetched result (limit+1)
     * @param  int                                           $limit
     * @param  list<array{column: string, dir: 'ASC'|'DESC'}> $orderBy
     * @param  callable(E): array<string, mixed>            $cursorExtractor  extracts cursor values from last item
     * @return self<E>
     */
    public static function fromOverfetch(
        array    $items,
        int      $limit,
        array    $orderBy,
        callable $cursorExtractor,
    ): self {
        $hasNext = count($items) > $limit;
        $items   = $hasNext ? array_slice(array: $items, offset: 0, length: $limit) : $items;

        $nextCursor = null;
        if ($hasNext && $items !== []) {
            $lastItem   = $items[count($items) - 1];
            $values     = $cursorExtractor($lastItem);
            $nextCursor = self::encodeCursor($values);
        }

        return new self(
            items: $items,
            hasNextPage: $hasNext,
            nextCursor: $nextCursor,
            orderBy: $orderBy,
        );
    }

    // ── Cursor codec ─────────────────────────────────────────────────────

    /**
     * Encodes a map of column → value into a URL-safe base64 cursor string,
     * dates as the ORM stores them (CursorPage::encodeCursor()).
     *
     * @param array<string, mixed> $values
     */
    public static function encodeCursor(array $values): string
    {
        return CursorPage::encodeCursor($values);
    }

    /**
     * Decodes a cursor string into a column → value map.
     *
     * Compatible with both CursorPage and CompositeCursorPage encoded cursors.
     *
     * @return non-empty-array<string, mixed>
     *
     * @throws InvalidCursorException when the cursor is not base64url JSON, is
     *                                not a map of columns, or has no value
     */
    public static function decodeCursor(string $cursor): array
    {
        $values = CursorPage::decodeCursor($cursor);

        // An empty map would mean "no cursor" to buildWhereFragment(), which
        // then filters nothing.
        return $values !== [] ? $values : throw InvalidCursorException::malformed();
    }

    // ── WHERE fragment generation ────────────────────────────────────────

    /**
     * Generates the portable WHERE SQL fragment and bindings for cursor-based
     * continuation from a decoded cursor map.
     *
     * For ORDER BY a DESC, b ASC with cursor {a: $va, b: $vb}:
     *   (a < :__cp_0_0) OR (a = :__cp_1_0 AND b > :__cp_1_1)
     *
     * An empty map means the first page, without a cursor: the fragment is
     * then `1=1`. decodeCursor() never returns one.
     *
     * @param  array<string, mixed>                          $cursorValues  from decodeCursor()
     * @param  list<array{column: string, dir: 'ASC'|'DESC'}> $orderBy
     * @return array{sql: string, bindings: array<string, mixed>}
     *
     * @throws InvalidCursorException when an ORDER BY column has no value, or
     *                                a list or a map as its value
     */
    public static function buildWhereFragment(array $cursorValues, array $orderBy): array
    {
        if ($orderBy === [] || $cursorValues === []) {
            return ['sql' => '1=1', 'bindings' => []];
        }

        self::refuseUnusableValues($cursorValues, $orderBy);

        // Portable expansion (no row-value syntax, which SQLite lacks):
        //   c1 >< :v   OR (c1 = :v AND c2 >< :v)   OR (c1 = :v AND c2 = :v AND c3 >< :v) ...
        // Each occurrence gets its OWN placeholder (__cp_{branch}_{position}):
        // MySQL rejects a repeated named placeholder with native prepares
        // (HY093), and index-based names stay valid for qualified columns.
        $paramColumns = [];
        $parts        = [];
        $n            = count($orderBy);

        for ($i = 0; $i < $n; $i++) {
            $terms = [];
            for ($j = 0; $j <= $i; $j++) {
                $col   = $orderBy[$j]['column'];
                $param = "__cp_{$i}_{$j}";
                $op    = $j < $i ? '=' : (strtoupper($orderBy[$j]['dir']) === 'DESC' ? '<' : '>');

                $terms[]              = "{$col} {$op} :{$param}";
                $paramColumns[$param] = $col;
            }
            $parts[] = '(' . implode(' AND ', $terms) . ')';
        }

        return [
            'sql'      => '(' . implode(' OR ', $parts) . ')',
            'bindings' => array_map(static fn(string $col): mixed => $cursorValues[$col], $paramColumns),
        ];
    }

    /**
     * Every ORDER BY column must be present: a partial cursor would leave
     * placeholders of later branches without a value. A list or a map, the
     * nested values of JSON, cannot be bound.
     *
     * @param array<string, mixed>                           $cursorValues
     * @param list<array{column: string, dir: 'ASC'|'DESC'}> $orderBy
     */
    private static function refuseUnusableValues(array $cursorValues, array $orderBy): void
    {
        foreach ($orderBy as $spec) {
            if (!array_key_exists($spec['column'], $cursorValues) || is_array($cursorValues[$spec['column']])) {
                throw InvalidCursorException::malformed();
            }
        }
    }
}
