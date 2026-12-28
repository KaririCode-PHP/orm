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
 * from the server's orderBy; anything else throws InvalidCursorException.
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
     * Encodes a map of column → value into a URL-safe base64 cursor string.
     *
     * @param array<string, mixed> $values
     */
    public static function encodeCursor(array $values): string
    {
        return rtrim(strtr(string: base64_encode(json_encode($values, JSON_THROW_ON_ERROR)), from: '+/', to: '-_'), '=');
    }

    /**
     * Decodes a cursor string into a column → value map.
     *
     * Compatible with both CursorPage and CompositeCursorPage encoded cursors.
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

        $json = base64_decode($padded, strict: true);

        if ($json === false) {
            return [];
        }

        try {
            $data = json_decode(json: $json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (!is_array($data)) {
            return [];
        }

        foreach (array_keys($data) as $column) {
            if (!is_string($column)) {
                return [];
            }
        }

        return self::stringKeyed($data);
    }

    // ── WHERE fragment generation ────────────────────────────────────────

    /**
     * Generates the portable WHERE SQL fragment and bindings for cursor-based
     * continuation from a decoded cursor map.
     *
     * For ORDER BY a DESC, b ASC with cursor {a: $va, b: $vb}:
     *   (a < :cp_a) OR (a = :cp_a AND b > :cp_b)
     *
     * @param  array<string, mixed>                          $cursorValues  from decodeCursor()
     * @param  list<array{column: string, dir: 'ASC'|'DESC'}> $orderBy
     * @return array{sql: string, bindings: array<string, mixed>}
     */
    public static function buildWhereFragment(array $cursorValues, array $orderBy): array
    {
        if ($orderBy === [] || $cursorValues === []) {
            return ['sql' => '1=1', 'bindings' => []];
        }

        // Every ORDER BY column must be present: a partial cursor would leave
        // placeholders of later branches without a value.
        foreach ($orderBy as $spec) {
            if (!array_key_exists($spec['column'], $cursorValues)) {
                throw InvalidCursorException::malformed();
            }
        }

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
