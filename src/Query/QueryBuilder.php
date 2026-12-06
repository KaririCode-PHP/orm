<?php

declare(strict_types=1);

namespace KaririCode\ORM\Query;

use KaririCode\ORM\Contract\Specification;
use KaririCode\ORM\Exception\QueryDefinitionException;
use KaririCode\ORM\Mapping\ClassMetadata;

// ── QueryBuilder ─────────────────────────────────────────────────────

/**
 * Fluent, immutable-result SQL query builder for SELECT statements.
 *
 * Each mutating method returns a new QueryBuilder — no shared mutable state.
 * The builder resolves PHP property names to column names via ClassMetadata,
 * ensuring every column reference is validated at build time.
 *
 * All values are PDO-parameterized (never interpolated). Parameter names are
 * auto-suffixed with a counter (_0, _1, ...) to prevent collisions when the
 * same column appears in multiple conditions.
 *
 * Usage:
 *   $qb = new QueryBuilder($metadata);
 *   $frag = $qb
 *       ->where('status', '=', 'active')
 *       ->andWhere('tenant_id', '=', $tenantId)
 *       ->orderBy(OrderBy::desc('created_at'))
 *       ->limit(20)
 *       ->build();
 */
final class QueryBuilder
{
    /** @var list<SqlFragment> */
    private array $conditions = [];

    /** @var list<OrderBy> */
    private array $orders = [];

    private ?int $limit  = null;
    private ?int $offset = null;

    /** @var list<string> extra JOIN clauses (raw SQL — use sparingly) */
    private array $joins = [];

    private int $paramCounter = 0;

    public function __construct(private readonly ClassMetadata $metadata) {}

    // ── Conditions ───────────────────────────────────────────────────────

    /**
     * Adds a WHERE condition (AND-joined).
     *
     * @param mixed $value — bound via PDO, never interpolated
     */
    public function where(string $property, string $operator, mixed $value): self
    {
        return $this->addCondition($property, $operator, $value, 'AND');
    }

    public function andWhere(string $property, string $operator, mixed $value): self
    {
        return $this->addCondition($property, $operator, $value, 'AND');
    }

    public function orWhere(string $property, string $operator, mixed $value): self
    {
        return $this->addCondition($property, $operator, $value, 'OR');
    }

    public function whereNull(string $property): self
    {
        $col   = $this->resolveColumn($property);
        $clone = clone $this;
        $clone->conditions[] = SqlFragment::of("{$col} IS NULL");
        return $clone;
    }

    public function whereNotNull(string $property): self
    {
        $col   = $this->resolveColumn($property);
        $clone = clone $this;
        $clone->conditions[] = SqlFragment::of("{$col} IS NOT NULL");
        return $clone;
    }

    /**
     * Adds an IN condition.
     *
     * @param list<mixed> $values
     */
    public function whereIn(string $property, array $values): self
    {
        if ($values === []) {
            // IN () is invalid SQL — produce a never-true condition
            $clone = clone $this;
            $clone->conditions[] = SqlFragment::of('1 = 0');
            return $clone;
        }

        $col      = $this->resolveColumn($property);
        $clone    = clone $this;
        ++$clone->paramCounter;
        $name     = self::parameterName($col);
        $keys     = array_map(static fn(int $i): string => "in_{$name}_{$clone->paramCounter}_{$i}", array_keys($values));
        $params   = array_map(static fn(string $key): string => ":{$key}", $keys);
        $bindings = array_combine($keys, $values);

        $clone->conditions[] = SqlFragment::of(
            "{$col} IN (" . implode(', ', $params) . ')',
            $bindings,
        );

        return $clone;
    }

    /** Appends a specification's SQL fragment as an AND condition. */
    public function withSpecification(Specification $spec): self
    {
        $frag  = $spec->toSqlFragment();
        $clone = clone $this;
        $clone->conditions[] = $frag;
        return $clone;
    }

    // ── Ordering & Pagination ────────────────────────────────────────────

    public function orderBy(OrderBy $order): self
    {
        $clone          = clone $this;
        $clone->orders[] = $order;
        return $clone;
    }

    public function limit(int $limit): self
    {
        $clone        = clone $this;
        $clone->limit = $limit;
        return $clone;
    }

    public function offset(int $offset): self
    {
        $clone         = clone $this;
        $clone->offset = $offset;
        return $clone;
    }

    // ── Joins ────────────────────────────────────────────────────────────

    /**
     * Appends a raw JOIN clause.
     *
     * Prefer relation-aware loading via RelationLoader over raw JOINs —
     * use this only for reporting queries where the overhead of separate
     * queries is unacceptable.
     */
    public function join(string $rawJoinClause): self
    {
        $clone          = clone $this;
        $clone->joins[] = $rawJoinClause;
        return $clone;
    }

    // ── Build ────────────────────────────────────────────────────────────

    /**
     * Compiles the builder state into a SELECT SqlFragment.
     *
     * Columns defaults to '*' — callers that need specific columns pass them
     * as a raw list; the ORM's hydrator always fetches all mapped columns.
     *
     * @param list<string> $columns
     */
    public function build(array $columns = ['*']): SqlFragment
    {
        $table   = $this->metadata->qualifiedTable();
        $colList = implode(', ', $columns);
        $sql     = "SELECT {$colList} FROM {$table}";

        foreach ($this->joins as $join) {
            $sql .= " {$join}";
        }

        [$whereClause, $bindings] = $this->buildWhereClause();
        $sql .= $whereClause;

        if ($this->orders !== []) {
            $sql .= ' ORDER BY ' . implode(', ', array_map(
                static fn(OrderBy $o) => $o->toSql(),
                $this->orders,
            ));
        }

        if ($this->limit !== null) {
            $sql .= " LIMIT {$this->limit}";
        }

        if ($this->offset !== null) {
            $sql .= " OFFSET {$this->offset}";
        }

        return SqlFragment::of($sql, $bindings);
    }

    /**
     * Builds a COUNT(*) variant of the current WHERE clause.
     */
    public function buildCount(): SqlFragment
    {
        $table = $this->metadata->qualifiedTable();
        $sql   = "SELECT COUNT(*) AS cnt FROM {$table}";

        [$whereClause, $bindings] = $this->buildWhereClause();
        $sql .= $whereClause;

        return SqlFragment::of($sql, $bindings);
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * Compiles all accumulated conditions into a WHERE clause string and
     * the merged bindings array.
     *
     * Each condition body is wrapped in parentheses to preserve SQL operator
     * precedence. Without this, a top-level OR inside a composed Specification
     * (e.g. "(a) OR (b)") would break out of the surrounding AND-chain:
     *   WHERE deleted_at IS NULL AND (a) OR (b)
     * parses as
     *   WHERE (deleted_at IS NULL AND a) OR (b)
     * leaking soft-deleted / cross-tenant rows through the OR branch. Wrapping
     * yields the correct
     *   WHERE (deleted_at IS NULL) AND ((a) OR (b)).
     *
     * Returns ['', []] when there are no conditions.
     *
     * @return array{string, array<string, mixed>}
     */
    private function buildWhereClause(): array
    {
        if ($this->conditions === []) {
            return ['', []];
        }

        $parts    = [];
        $bindings = [];

        foreach ($this->conditions as $i => $frag) {
            $sql   = ltrim($frag->sql);
            $upper = strtoupper($sql);

            // Separate the leading boolean operator (if any) from the predicate body.
            // addCondition() embeds 'AND '/'OR '; whereNull/whereNotNull/whereIn/
            // withSpecification do not (default to AND).
            if (str_starts_with($upper, 'AND ')) {
                $boolean = 'AND';
                $body    = substr($sql, 4);
            } elseif (str_starts_with($upper, 'OR ')) {
                $boolean = 'OR';
                $body    = substr($sql, 3);
            } else {
                $boolean = 'AND';
                $body    = $sql;
            }

            // Parenthesize the body to preserve operator precedence (see docblock).
            $body = "({$body})";

            $parts[]  = $i === 0 ? $body : "{$boolean} {$body}";
            $bindings = array_merge($bindings, $frag->bindings);
        }

        return [' WHERE ' . implode(' ', $parts), $bindings];
    }

    private function addCondition(
        string $property,
        string $operator,
        mixed  $value,
        string $boolean,
    ): self {
        $col    = $this->resolveColumn($property);
        $key    = self::parameterName($col) . "_{$this->paramCounter}";
        // Always store the boolean prefix — build() uses it for i>0 conditions.
        // For i=0, build() takes the raw sql without the prefix (strips via hasBoolean check).
        $prefix = "{$boolean} ";

        $clone = clone $this;
        ++$clone->paramCounter;
        $clone->conditions[] = SqlFragment::of(
            "{$prefix}{$col} {$operator} :{$key}",
            [$key => $value],
        );

        return $clone;
    }

    /**
     * A placeholder name for a column: a table-qualified name ("u.email") is
     * no valid PDO parameter name, so its dot becomes an underscore.
     */
    private static function parameterName(string $column): string
    {
        return str_replace('.', '_', $column);
    }

    private function resolveColumn(string $property): string
    {
        $col = $this->metadata->columnForProperty($property);

        if ($col !== null) {
            return $col->columnName;
        }

        // Unmapped names are allowed for reporting queries, but only as plain
        // (optionally table-qualified) identifiers — never arbitrary SQL.
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $property) !== 1) {
            throw QueryDefinitionException::invalidIdentifier();
        }

        return $property;
    }
}
