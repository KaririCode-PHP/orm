<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\ReadModel;

use KaririCode\ORM\Exception\CursorRequiresOrderByException;
use KaririCode\ORM\Core\Cache\QueryCache\NullQueryCache;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\QueryCache;
use KaririCode\ORM\Exception\InvalidCursorException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Core\Pagination\CompositeCursorPage;
use KaririCode\ORM\Core\Pagination\CursorPage;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── ReadModelQuery ───────────────────────────────────────────────────

/**
 * Builds and runs a free-form SELECT for read models: raw expressions,
 * joins, grouping and aggregates, with optional result caching and keyset
 * pagination.
 *
 * where() and orWhere() take SQL with named bindings; get(), first() and
 * count() run it through the connection and hydrate with
 * ReadModelHydrator. withCache() keys results by tag and SQL; a hit
 * re-hydrates the cached rows. Inside a transaction every call reads the
 * database and the cache stays as it is. cursorPaginate() groups the user
 * conditions in parentheses, then adds the keyset predicate built from the
 * server's ORDER BY (or cursorColumns) and the cursor's values, always bound.
 *
 * Preconditions: from(), select(), join(), orderBy(), groupBy() and having()
 * take trusted SQL; values go through bindings. Queries carry no tenant
 * predicate and run outside the repositories' tenant transaction: on RLS
 * tables run them inside Session::transactional(), on MySQL add the tenant
 * condition yourself.
 *
 * Thread-safety: builder methods return new instances; the cache is shared.
 *
 * Side effects: database reads and cache writes.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\ReadModel\ReadModel;
 * use KaririCode\ORM\Core\ReadModel\ReadModelHydrator;
 * use KaririCode\ORM\Core\ReadModel\ReadModelQuery;
 *
 * final readonly class OrderSummary implements ReadModel
 * {
 *     public function __construct(public int $id, public int $itemCount) {}
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE items (order_id INTEGER)');
 * $db->execute('INSERT INTO items VALUES (1), (2), (2), (3)');
 * $page = (new ReadModelQuery(OrderSummary::class, $db, new ReadModelHydrator()))
 *     ->from('items')
 *     ->select('order_id AS id, COUNT(*) AS item_count')
 *     ->groupBy('order_id')
 *     ->orderBy('id')
 *     ->cursorPaginate(limit: 2);
 *
 * assert($page->items[1]->itemCount === 2 && $page->hasMore);
 * ```
 *
 * References: ADR-008, ADR-012; SPEC-001 §9, §11.2.
 *
 * @template T of ReadModel
 *
 * @api
 */
final class ReadModelQuery
{
    private string  $table      = '';
    private string  $selectExpr = '*';
    /** @var list<string> */
    private array   $joins      = [];

    /** @var list<array{sql: string, boolean: string}> */
    private array   $conditions = [];

    /** @var array<string, mixed> */
    private array   $bindings   = [];

    /** @var list<string> */
    private array   $orderBys   = [];
    private ?int    $limit      = null;
    private ?int    $offset     = null;
    private ?string $groupBy    = null;
    private ?string $having     = null;

    // ── Cache ────────────────────────────────────────────────────────────
    private QueryCache  $queryCache;
    private int         $cacheTtl    = 0;
    private ?string     $cacheKeyTag = null;

    /**
     * @param class-string<T>      $readModelClass
     */
    public function __construct(
        private readonly string            $readModelClass,
        private readonly DatabaseConnection        $connection,
        private readonly ReadModelHydrator $hydrator,
        ?QueryCache                        $queryCache = null,
    ) {
        $this->queryCache = $queryCache ?? new NullQueryCache();
    }

    // ── Builder methods ──────────────────────────────────────────────────

    /** @return self<T> */
    public function from(string $table): self
    {
        $clone = clone $this;
        $clone->table = $table;
        return $clone;
    }

    /** @return self<T> */
    public function select(string $expr): self
    {
        $clone = clone $this;
        $clone->selectExpr = $expr;
        return $clone;
    }

    /** @return self<T> */
    public function join(string $clause): self
    {
        $clone          = clone $this;
        $clone->joins[] = $clause;
        return $clone;
    }

    /**
     * Appends a raw AND WHERE condition.
     *
     * @param array<string, mixed> $bindings
     * @return self<T>
     */
    public function where(string $condition, array $bindings = []): self
    {
        $clone               = clone $this;
        $clone->conditions[] = ['sql' => $condition, 'boolean' => 'AND'];
        $clone->bindings     = SqlFragment::bindingsOf($clone->bindings, $bindings);
        return $clone;
    }

    /**
     * Appends a raw OR WHERE condition.
     *
     * @param array<string, mixed> $bindings
     * @return self<T>
     */
    public function orWhere(string $condition, array $bindings = []): self
    {
        $clone               = clone $this;
        $clone->conditions[] = ['sql' => $condition, 'boolean' => 'OR'];
        $clone->bindings     = SqlFragment::bindingsOf($clone->bindings, $bindings);
        return $clone;
    }

    /** @return self<T> */
    public function orderBy(string $expr): self
    {
        $clone             = clone $this;
        $clone->orderBys[] = $expr;
        return $clone;
    }

    /** @return self<T> */
    public function groupBy(string $expr): self
    {
        $clone          = clone $this;
        $clone->groupBy = $expr;
        return $clone;
    }

    /** @return self<T> */
    public function having(string $expr): self
    {
        $clone         = clone $this;
        $clone->having = $expr;
        return $clone;
    }

    /** @return self<T> */
    public function limit(int $limit): self
    {
        $clone        = clone $this;
        $clone->limit = $limit;
        return $clone;
    }

    /** @return self<T> */
    public function offset(int $offset): self
    {
        $clone         = clone $this;
        $clone->offset = $offset;
        return $clone;
    }


    /**
     * Enables result caching for subsequent get()/first() calls.
     *
     * The cache key is derived from SQL + bindings (SHA-256). The same query
     * builder instance can be cloned with different TTLs for different callers.
     *
     * The key holds neither the tenant nor the user, so a query whose rows
     * depend on them names them in its conditions. Inside a transaction, where
     * row-level security applies the tenant, nothing is cached.
     *
     * @param int         $ttlSeconds  0 = cache indefinitely
     * @param string|null $keyTag      optional prefix for manual invalidation
     * @return self<T>
     */
    public function withCache(int $ttlSeconds = 60, ?string $keyTag = null): self
    {
        $clone              = clone $this;
        $clone->cacheTtl    = $ttlSeconds;
        // Auto-generate a stable key tag from the read-model class when not provided.
        // Without a tag the cache gate ($cacheKeyTag !== null) would never activate,
        // making withCache(ttl) silently a no-op.
        $clone->cacheKeyTag = $keyTag ?? $this->readModelClass;
        return $clone;
    }

    public function invalidateCache(): void
    {
        [$sql, $bindings] = $this->buildSql();
        $this->queryCache->delete($this->buildCacheKey($sql, $bindings));
    }

    // ── Execution ────────────────────────────────────────────────────────

    /**
     * Runs the query and hydrates each row as a read model.
     *
     * @return list<T>
     */
    public function get(): array
    {
        [$sql, $bindings] = $this->buildSql();

        // cacheKeyTag set iff withCache() was called. Rows read inside a transaction
        // can be those of its tenant alone (row-level security) or uncommitted, and
        // the key tells neither.
        if ($this->cacheKeyTag !== null && !$this->connection->inTransaction()) {
            $cacheKey = $this->buildCacheKey($sql, $bindings);
            $cached   = $this->queryCache->get($cacheKey);
            if ($cached !== null) {
                return $this->hydrator->hydrateAll($this->readModelClass, $cached);
            }
            $rows = $this->connection->fetchAll($sql, $bindings);
            $this->queryCache->set(key: $cacheKey, rows: $rows, ttlSeconds: $this->cacheTtl);
            return $this->hydrator->hydrateAll($this->readModelClass, $rows);
        }

        $rows = $this->connection->fetchAll($sql, $bindings);
        return $this->hydrator->hydrateAll($this->readModelClass, $rows);
    }

    /**
     * Returns a single read-model or null.
     *
     * @return T|null
     */
    public function first(): ?ReadModel
    {
        $results = $this->limit(1)->get();
        return $results[0] ?? null;
    }

    /**
     * Returns cursor-paginated results (keyset, O(1) regardless of offset).
     *
     * Call orderBy() first. Without it the first page still comes back, in no
     * defined order and with a nextCursor when there are more rows, but the
     * call that passes that cursor throws CursorRequiresOrderByException. A
     * cursor compares columns of the tables in the WHERE, so an expression, or
     * the alias that select() gives to one, such as an aggregate, comes after
     * them or is refused the same way. The columns of the ORDER BY are NOT NULL
     * and together unique, as CompositeCursorPage asks.
     *
     * @param int                                        $limit
     * @param string|null                                $cursor         encoded cursor from previous page
     * @param (callable(T): array<string, mixed>)|null       $cursorExtractor
     *        required for custom composite cursors; defaults to first property of the DTO
     * @param list<string>                               $cursorColumns  narrows the cursor to these ORDER BY columns
     * @return CursorPage<T>
     *
     * @throws CursorRequiresOrderByException when a cursor comes and neither orderBy() nor
     *                                        $cursorColumns names a column, or an expression
     *                                        comes before one in the ORDER BY
     * @throws InvalidCursorException         when the cursor is malformed, or lacks a plain value for
     *                                        an ORDER BY column
     * @throws QueryException                 when the statement fails; PostgreSQL refuses a cursor value
     *                                        that does not fit the type of its column
     */
    public function cursorPaginate(
        int      $limit,
        ?string  $cursor          = null,
        ?callable $cursorExtractor = null,
        array     $cursorColumns   = [],
    ): CursorPage {
        // User conditions are grouped first: appending the cursor predicate to
        // "a OR b" would otherwise yield "a OR b AND cursor" = "a OR (b AND cursor)",
        // ignoring the cursor for rows matching "a" (duplicates, endless paging).
        $qb = $this->groupedConditions()->limit($limit + 1);

        if ($cursor !== null) {
            // Columns and directions come from the SERVER (the ORDER BY, optionally
            // narrowed by $cursorColumns); only VALUES come from the client cursor,
            // always as bound parameters (Laravel's cursorPaginate() model).
            $spec = $this->cursorSpec($cursorColumns);
            if ($spec === []) {
                throw CursorRequiresOrderByException::missing();
            }

            $cursorData = CompositeCursorPage::decodeCursor($cursor);
            $columns    = array_map(static fn(array $item): string => $item['column'], $spec);
            $values     = array_combine(
                $columns,
                array_map(static fn(string $col): mixed => self::cursorValue($cursorData, $col), $columns),
            );

            // Keyset predicate honouring every column's direction (ASC → >, DESC → <)
            $fragment = CompositeCursorPage::buildWhereFragment($values, $spec);
            $qb       = $qb->where($fragment['sql'], $fragment['bindings']);
        }

        $rows = $qb->get();

        $extractor = $cursorExtractor ?? $this->firstPropertyOf(...);

        return CursorPage::fromOverfetch(
            items: $rows,
            limit: $limit,
            cursorExtractor: $extractor,
        );
    }

    /**
     * Default cursor: the first public property of the read model, under its
     * own name and under the snake_case name of the column that filled it.
     *
     * @param T $item
     * @return array<string, mixed>
     */
    private function firstPropertyOf(ReadModel $item): array
    {
        // The first public, non-static, initialized property — what
        // get_object_vars() lists first from outside the object.
        foreach ((new \ReflectionObject($item))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if (!$property->isStatic() && $property->isInitialized($item)) {
                $name      = $property->getName();
                $snakeCase = strtolower((string) preg_replace(pattern: '/[A-Z]/', replacement: '_$0', subject: lcfirst($name)));

                return array_fill_keys([$name, $snakeCase], $property->getValue($item));
            }
        }

        return [];
    }

    /**
     * The client cursor's value for an ORDER BY column, under its full name
     * or, for a table-qualified column, under the bare column name.
     *
     * @param array<string, mixed> $cursorData
     */
    private static function cursorValue(array $cursorData, string $column): mixed
    {
        if (array_key_exists($column, $cursorData)) {
            return $cursorData[$column];
        }

        $dot  = strrpos($column, '.');
        $bare = $dot === false ? $column : substr($column, $dot + 1);

        return array_key_exists($bare, $cursorData) ? $cursorData[$bare] : throw InvalidCursorException::malformed();
    }

    /**
     * Cursor columns with their ORDER BY direction. Plain column references
     * only; an expression after them changes no page, because they are unique,
     * and one before them is refused. When $only is given, the spec is narrowed
     * to those columns (direction from the ORDER BY, ASC when the column is not
     * ordered), and the caller answers for the rest.
     *
     * @param  list<string> $only
     * @return list<array{column: string, dir: 'ASC'|'DESC'}>
     */
    private function cursorSpec(array $only = []): array
    {
        $ordered    = [];
        $isComputed = false;
        foreach ($this->orderBys as $expr) {
            if (preg_match(pattern: '/^\s*([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?)(?:\s+(ASC|DESC))?\s*$/i', subject: $expr, matches: $m) !== 1 || $this->isAliasOfExpression($m[1])) {
                $isComputed = true;
                continue;
            }
            if ($isComputed && $only === []) {
                throw CursorRequiresOrderByException::expressionFirst();
            }
            $ordered[$m[1]] = strtoupper($m[2] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';
        }

        $columns = $only !== [] ? $only : array_keys($ordered);

        return array_map(
            static fn(string $col): array => ['column' => $col, 'dir' => $ordered[$col] ?? 'ASC'],
            $columns,
        );
    }

    /** Whether select() gives the name to an expression. The WHERE does not know it, or takes it for a column of the table. */
    private function isAliasOfExpression(string $name): bool
    {
        $alias = '["`]?' . preg_quote($name, '/') . '["`]?\s*(?:,|$)/i';

        return preg_match("/(?:\\bAS\\s+|\\)\\s*){$alias}", $this->selectExpr) === 1
            && preg_match("/(?:^|,)\\s*(?:DISTINCT\\s+)?[\\w.\"`]+\\s+AS\\s+{$alias}", $this->selectExpr) !== 1;
    }

    /**
     * How many rows get() reads without a limit. A query with groupBy() or
     * having(), or whose select() is DISTINCT, is counted as a whole: its rows
     * are the groups, or the different ones, not the rows of the table.
     */
    public function count(): int
    {
        $whole = $this->groupBy !== null || $this->having !== null || preg_match('/^\s*DISTINCT\b/i', $this->selectExpr) === 1;
        $query = $whole ? $this : $this->select('COUNT(*) AS cnt');
        [$sql, $bindings] = $query->buildSql(withOrderBy: false, withLimit: false);
        $row = $this->connection->fetchOne($whole ? "SELECT COUNT(*) AS cnt FROM ({$sql}) AS counted" : $sql, $bindings);

        return (int) filter_var($row['cnt'] ?? 0, FILTER_VALIDATE_INT);
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * Clone whose WHERE conditions are collapsed into one parenthesized AND group.
     *
     * @return self<T>
     */
    private function groupedConditions(): self
    {
        if ($this->conditions === []) {
            return $this;
        }

        $parts = [];
        foreach ($this->conditions as $i => $cond) {
            $parts[] = $i === 0 ? "({$cond['sql']})" : "{$cond['boolean']} ({$cond['sql']})";
        }

        $clone             = clone $this;
        $clone->conditions = [['sql' => '(' . implode(' ', $parts) . ')', 'boolean' => 'AND']];

        return $clone;
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function buildSql(bool $withOrderBy = true, bool $withLimit = true): array
    {
        $sql = "SELECT {$this->selectExpr} FROM {$this->table}"
            . implode('', array_map(static fn(string $join): string => " {$join}", $this->joins))
            . $this->whereClause()
            . ($this->groupBy !== null ? " GROUP BY {$this->groupBy}" : '')
            . ($this->having !== null ? " HAVING {$this->having}" : '')
            . ($withOrderBy && $this->orderBys !== [] ? ' ORDER BY ' . implode(', ', $this->orderBys) : '')
            . ($withLimit ? $this->limitClause() : '');

        return [$sql, $this->bindings];
    }

    /**
     * " WHERE (a) AND (b) OR (c)" from the conditions in order, or "" without
     * any. Each one has its parentheses, as in QueryBuilder (ADR-004): an OR
     * inside one would otherwise leave the AND chain and return rows that the
     * others exclude, those of another tenant among them.
     */
    private function whereClause(): string
    {
        if ($this->conditions === []) {
            return '';
        }

        $parts = array_map(
            fn(int $i): string => $i === 0
                ? "({$this->conditions[$i]['sql']})"
                : "{$this->conditions[$i]['boolean']} ({$this->conditions[$i]['sql']})",
            array_keys($this->conditions),
        );

        return ' WHERE ' . implode(' ', $parts);
    }

    private function limitClause(): string
    {
        return ($this->limit !== null ? " LIMIT {$this->limit}" : '')
            . ($this->offset !== null ? " OFFSET {$this->offset}" : '');
    }

    /** @param array<string, mixed> $bindings */
    private function buildCacheKey(string $sql, array $bindings): string
    {
        $tag = $this->cacheKeyTag !== null ? $this->cacheKeyTag . ':' : '';
        return $tag . hash('sha256', $sql . serialize($bindings));
    }
}
