<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Query;

use KaririCode\ORM\Exception\UnsafeQueryException;
use KaririCode\ORM\Exception\InvalidIdentifierException;
use KaririCode\ORM\Contract\Specification;
use KaririCode\ORM\Core\Mapping\ClassMetadata;

// ── QueryBuilder ─────────────────────────────────────────────────────

/**
 * Builds the SELECT of one entity's table as a SqlFragment; every method
 * returns a new builder.
 *
 * Columns in where(), whereIn() and orderBy() may be property names, mapped
 * to their columns, or other names that must be plain identifiers
 * (optionally table-qualified). Every value is bound: placeholders are the
 * column with dots replaced by underscores and a counter (`status_0`,
 * `in_status_1_0`), so repeated columns never clash. whereIn([]) yields
 * `1 = 0`. Specifications append their fragment with their own leading
 * AND or OR. join() is raw SQL.
 *
 * Preconditions: join() takes trusted SQL only; limit() and offset() take
 * non-negative integers.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none; it only builds SQL.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Query\OrderBy;
 * use KaririCode\ORM\Core\Query\QueryBuilder;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public string $status;
 * }
 *
 * $query = (new QueryBuilder((new AttributeReader())->read(Order::class)))
 *     ->where('status', '=', 'open')
 *     ->orderBy(OrderBy::desc('id'))
 *     ->limit(20)
 *     ->build();
 *
 * assert($query->sql === 'SELECT * FROM orders WHERE (status = :status_0) ORDER BY id DESC LIMIT 20');
 * assert($query->bindings === ['status_0' => 'open']);
 * ```
 *
 * References: SPEC-001 §7.1, §7.2; Spec V4.3.3 E-047.
 *
 * @api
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
        return $this->addCondition(property: $property, operator: $operator, value: $value, boolean: 'AND');
    }

    public function andWhere(string $property, string $operator, mixed $value): self
    {
        return $this->addCondition(property: $property, operator: $operator, value: $value, boolean: 'AND');
    }

    public function orWhere(string $property, string $operator, mixed $value): self
    {
        return $this->addCondition(property: $property, operator: $operator, value: $value, boolean: 'OR');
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

    /**
     * Appends a specification's SQL fragment; a leading OR or AND is kept as
     * its boolean, and refused on a tenant-scoped table (ADR-024). An empty
     * fragment adds no condition.
     */
    public function withSpecification(Specification $spec): self
    {
        $frag  = $spec->toSqlFragment();
        $clone = clone $this;
        if ($frag->isEmpty()) {
            return $clone;
        }
        if ($this->metadata->rlsEnabled && preg_match('/^\s*(?:OR|AND)\b/i', $frag->sql) === 1) {
            throw UnsafeQueryException::specificationWidensScope();
        }
        $clone->conditions[] = $frag;
        return $clone;
    }

    // ── Ordering & Pagination ────────────────────────────────────────────

    /**
     * The column goes through the same resolution as a WHERE column: a mapped
     * property becomes its column, any other name must be a plain identifier.
     * A sort column often comes from a request, and ORDER BY cannot bind it.
     */
    public function orderBy(OrderBy $order): self
    {
        $clone          = clone $this;
        $clone->orders[] = OrderBy::of($this->resolveColumn($order->column), $order->direction);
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
        foreach ($columns as $column) {
            if ($column !== '*' && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\.(?:[A-Za-z_][A-Za-z0-9_]*|\*))?\z/', $column) !== 1) {
                throw UnsafeQueryException::columnNotPlain();
            }
        }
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

        $parts       = [];
        $bindingSets = [];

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

            $parts[]       = $i === 0 ? $body : "{$boolean} {$body}";
            $bindingSets[] = $frag->bindings;
        }

        // One merge after the loop, not a copy per condition (KC-PERF-002).
        $bindings = array_merge(...$bindingSets);
        if (count($bindings) !== array_sum(array_map(count(...), $bindingSets))) {
            throw UnsafeQueryException::bindingCollision();
        }

        return [' WHERE ' . implode(' ', $parts), $bindings];
    }

    private function addCondition(
        string $property,
        string $operator,
        mixed  $value,
        string $boolean,
    ): self {
        if (!in_array(needle: strtoupper($operator), haystack: ['=', '<>', '!=', '>', '<', '>=', '<=', 'LIKE', 'NOT LIKE', 'ILIKE', 'NOT ILIKE', '<=>'], strict: true)) {
            throw UnsafeQueryException::operatorNotAllowed();
        }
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
        return str_replace(search: '.', replace: '_', subject: $column);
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
            throw InvalidIdentifierException::given();
        }

        return $property;
    }
}
