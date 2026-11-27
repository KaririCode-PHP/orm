<?php

declare(strict_types=1);

namespace KaririCode\ORM\Query;

use KaririCode\ORM\Exception\QueryDefinitionException;

// ── OrderBy ──────────────────────────────────────────────────────────

/**
 * Immutable ORDER BY clause descriptor.
 *
 * column is the SQL column name (not PHP property name) — the QueryBuilder
 * resolves property→column mapping before constructing the OrderBy.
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
            throw QueryDefinitionException::invalidOrderDirection($direction);
        }
        return new self($column, $dir);
    }

    public function toSql(): string
    {
        return "{$this->column} {$this->direction}";
    }
}
