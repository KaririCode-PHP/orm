<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Query;

use KaririCode\ORM\Exception\InvalidOrderDirectionException;

// ── OrderBy ──────────────────────────────────────────────────────────

/**
 * One ORDER BY term: a column and ASC or DESC.
 *
 * of() validates the direction (InvalidOrderDirectionException); the column
 * is checked by QueryBuilder::orderBy(), which maps a property name to its
 * column and accepts any other name only as a plain identifier, so a sort
 * column taken from a request cannot carry SQL.
 *
 * Preconditions: expressions (LOWER(name), NULLS LAST) are not columns;
 * use ReadModelQuery::orderBy() for them.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Query\OrderBy;
 *
 * assert(OrderBy::desc('created_at')->toSql() === 'created_at DESC');
 * assert(OrderBy::of('total', 'asc')->direction === OrderBy::ASC);
 * ```
 *
 * References: SPEC-001 §7.1; Spec V4.3.3 E-047.
 *
 * @api
 */
final class OrderBy
{
    public const ASC  = 'ASC';
    public const DESC = 'DESC';

    private function __construct(
        public readonly string $column,
        public readonly string $direction,
    ) {}

    public static function asc(string $column): self
    {
        return new self($column, self::ASC);
    }

    public static function desc(string $column): self
    {
        return new self($column, self::DESC);
    }

    public static function of(string $column, string $direction): self
    {
        $dir = strtoupper($direction);
        if ($dir !== self::ASC && $dir !== self::DESC) {
            throw InvalidOrderDirectionException::given($direction);
        }
        return new self($column, $dir);
    }

    public function toSql(): string
    {
        return "{$this->column} {$this->direction}";
    }
}
