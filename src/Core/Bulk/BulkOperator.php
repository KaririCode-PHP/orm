<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Bulk;

use KaririCode\ORM\Core\Connection\TransactionRollback;
use KaririCode\ORM\Exception\UnsafeQueryException;
use KaririCode\ORM\Exception\TenantBoundaryException;
use KaririCode\ORM\Exception\UpsertNoConflictColumnsException;
use KaririCode\ORM\Exception\UnknownPropertyException;
use KaririCode\ORM\Exception\InvalidDiscriminatorMapException;
use KaririCode\ORM\Exception\InvalidChunkSizeException;
use KaririCode\ORM\Exception\CompositeKeyNotSupportedException;
use KaririCode\ORM\Exception\BulkInsertNoColumnsException;
use KaririCode\ORM\Core\Cache\EntityCache;
use KaririCode\ORM\Core\Cache\NullCache;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Exception\QueryDefinitionException;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Schema\Dialect\DialectResolver;
use KaririCode\ORM\Core\UnitOfWork\SequenceGenerator;

// ── BulkOperator ─────────────────────────────────────────────────────

/**
 * Writes many rows of one entity class in chunked statements, bypassing the
 * unit of work: multi-row INSERT, CASE-based UPDATE, DELETE … IN and
 * dialect-specific upsert.
 *
 * Each call runs all its chunks in one transaction and rolls back on any
 * failure; chunkSize is the number of rows per statement. INSERT and upsert
 * write the insertable and embedded columns, after giving sequence-strategy
 * entities without an id their sequence values; update() writes the named
 * properties with `col = CASE id WHEN … ELSE col END`, so a row missing from
 * the chunk keeps its value. Entities are not tracked, behaviors and
 * callbacks do not run and the IdentityMap is not updated: use it for
 * imports and migrations, not for domain changes. After update(), delete()
 * and upsert() commit, the second-level cache drops the class's rows.
 *
 * Preconditions: all entities share the class of the first one (not
 * checked); update() and delete() need a single-column id; chunkSize >= 1
 * (QueryDefinitionException otherwise). Without a Dialect the connection's
 * driver picks one (DialectResolver): the upsert clause is ON CONFLICT on
 * PostgreSQL and SQLite, ON DUPLICATE KEY UPDATE on MySQL, which ignores
 * conflictColumns.
 *
 * Thread-safety: stateless between calls; do not call it inside another
 * transaction on the same connection.
 *
 * Side effects: database writes; returns the number of entities sent.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Bulk\BulkOperator;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 *
 * #[Entity(table: 'products')]
 * final class Product implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public string $name;
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT)');
 * $metadata = new MetadataRegistry(new AttributeReader());
 * $bulk = new BulkOperator($db, $metadata, new ReadonlyHydrator(new TypeRegistry()));
 * $products = array_map(function (int $id): Product {
 *     $product = new Product();
 *     [$product->id, $product->name] = [$id, "Notebook {$id}"];
 *     return $product;
 * }, range(1, 3));
 *
 * assert($bulk->insert($products, chunkSize: 2) === 3);
 * assert($db->fetchOne('SELECT COUNT(*) AS n FROM products') === ['n' => 3]);
 * ```
 *
 * References: SPEC-001 §12.
 *
 * @api
 */
final class BulkOperator
{
    private readonly Dialect $dialect;

    private readonly SequenceGenerator $sequences;

    /** The second-level cache whose rows update(), delete() and upsert() evict; see withCache(). */
    private EntityCache $cache;

    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly MetadataRegistry   $metadata,
        private readonly ReadonlyHydrator   $hydrator,
        ?Dialect $dialect = null,
    ) {
        $this->cache     = new NullCache();
        $this->dialect   = $dialect ?? DialectResolver::forDriver($connection->driverName());
        $this->sequences = new SequenceGenerator(connection: $connection, dialect: $this->dialect);
    }

    /**
     * Stream input through bounded multi-row inserts in one transaction.
     * @param iterable<Entity> $entities
     */
    public function insertBatches(iterable $entities, int $chunkSize = 500): int
    {
        if ($chunkSize < 1) {
            throw InvalidChunkSizeException::belowOne();
        }
        $total = 0;
        $batch = [];
        $this->connection->beginTransaction();
        try {
            foreach ($entities as $entity) {
                $batch[] = $entity;
                if (count($batch) === $chunkSize) {
                    $total += $this->insert($batch, $chunkSize);
                    $batch = [];
                }
            }
            $total += $this->insert($batch, $chunkSize);
            $this->connection->commit();
        } catch (\Throwable $error) {
            TransactionRollback::afterFailure($this->connection, $error);
            throw $error;
        }
        return $total;
    }

    // ── Public API ───────────────────────────────────────────────────────

    /** A copy that evicts the class's rows from $cache after update(), delete() and upsert() commit. */
    public function withCache(EntityCache $cache): self
    {
        $clone        = clone $this;
        $clone->cache = $cache;

        return $clone;
    }

    /**
     * Bulk INSERT entities in $chunkSize rows per statement.
     *
     * @param list<Entity> $entities  must all be the same class
     * @return int total rows inserted
     */
    public function insert(array $entities, int $chunkSize = 500): int
    {
        if ($chunkSize < 1) {
            throw InvalidChunkSizeException::belowOne();
        }

        if ($entities === []) {
            return 0;
        }

        $meta = $this->bulkMetadata($entities);
        $cols   = $meta->insertableColumns();

        if ($cols === [] && $meta->embedded === []) {
            throw BulkInsertNoColumnsException::forEntity($meta->class);
        }

        $this->assignSequenceIds(meta: $meta, entities: $entities);
        $total = 0;

        $this->connection->beginTransaction();
        try {
            foreach (array_chunk($entities, $chunkSize) as $chunk) {
                $total += $this->executeChunkInsert(meta: $meta, chunk: $chunk, cols: $cols);
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            TransactionRollback::afterFailure($this->connection, $e);
            throw $e;
        }

        return $total;
    }

    /**
     * Bulk UPDATE specific columns for a set of entities.
     *
     * Uses a single UPDATE per chunk via CASE WHEN to minimise round-trips.
     * ELSE clause prevents accidental NULL on rows not present in the chunk.
     *
     * @param list<Entity> $entities
     * @param list<string>          $columns  PHP property names to update
     * @return int total rows updated
     */
    public function update(array $entities, array $columns, int $chunkSize = 500): int
    {
        if ($chunkSize < 1) {
            throw InvalidChunkSizeException::belowOne();
        }

        if ($entities === [] || $columns === []) {
            return 0;
        }

        $meta = $this->bulkMetadata($entities);

        // CASE WHEN bulk update requires a single scalar PK for the identity column.
        // Composite PKs need multi-column CASE expressions — not supported in V4.x.
        if ($meta->isCompositePk()) {
            throw CompositeKeyNotSupportedException::inOperation('BulkOperator::update', $meta->class);
        }

        $total = 0;

        // Validate columns
        $colMetas = [];
        foreach ($columns as $prop) {
            $colMeta = $meta->columnForProperty($prop);
            if (!$this->writable($meta, $colMeta)) {
                throw UnknownPropertyException::named($meta->class, $prop);
            }
            $colMetas[] = $colMeta;
        }

        $this->connection->beginTransaction();
        try {
            foreach (array_chunk($entities, $chunkSize) as $chunk) {
                $total += $this->executeChunkUpdate(meta: $meta, chunk: $chunk, colMetas: $colMetas);
            }
            $this->connection->commit();
            $this->evictClass($meta);
        } catch (\Throwable $e) {
            TransactionRollback::afterFailure($this->connection, $e);
            throw $e;
        }

        return $total;
    }

    /**
     * Bulk DELETE entities by primary key.
     *
     * @param list<Entity> $entities
     * @return int total rows deleted
     */
    public function delete(array $entities, int $chunkSize = 500): int
    {
        if ($chunkSize < 1) {
            throw InvalidChunkSizeException::belowOne();
        }

        if ($entities === []) {
            return 0;
        }

        $meta = $this->bulkMetadata($entities);

        // WHERE id IN (...) requires a single scalar PK.
        if ($meta->isCompositePk()) {
            throw CompositeKeyNotSupportedException::inOperation('BulkOperator::delete', $meta->class);
        }

        $total = 0;

        $this->connection->beginTransaction();
        try {
            foreach (array_chunk($entities, $chunkSize) as $chunk) {
                $total += $this->executeChunkDelete($meta, $chunk);
            }
            $this->connection->commit();
            $this->evictClass($meta);
        } catch (\Throwable $e) {
            TransactionRollback::afterFailure($this->connection, $e);
            throw $e;
        }

        return $total;
    }

    /**
     * Bulk upsert: INSERT … ON CONFLICT … DO UPDATE.
     *
     * Inserts each entity; on unique-constraint conflict the specified
     * $updateColumns are updated. Safe to call when unsure if rows exist.
     *
     * @param list<Entity>      $entities
     * @param list<string>      $conflictColumns  DB column names forming the unique constraint
     * @param list<string>|null $updateColumns    DB column names to update on conflict;
     *                                            null = all insertable columns except the id
     * @return int total rows upserted (inserted + updated)
     */
    public function upsert(
        array   $entities,
        array   $conflictColumns,
        ?array  $updateColumns = null,
        int     $chunkSize = 500,
    ): int {
        if ($chunkSize < 1) {
            throw InvalidChunkSizeException::belowOne();
        }

        if ($entities === []) {
            return 0;
        }

        if ($conflictColumns === []) {
            throw UpsertNoConflictColumnsException::forEntity($this->metadata->get($entities[0]::class)->class);
        }

        $meta = $this->bulkMetadata($entities);
        $cols    = $meta->insertableColumns();

        if ($cols === [] && $meta->embedded === []) {
            throw BulkInsertNoColumnsException::forEntity($meta->class);
        }

        $this->assignSequenceIds(meta: $meta, entities: $entities);

        // Default: update all insertable columns except the primary key, and the embedded columns
        if ($updateColumns === null) {
            $idColName    = $meta->idColumn->columnName;
            $updateColumns = [
                ...array_map(
                    static fn($c) => $c->columnName,
                    array_filter($cols, static fn($c) => $c->columnName !== $idColName),
                ),
                ...$this->hydrator->embeddedColumnNames($meta),
            ];
        }

        $this->checkColumns(meta: $meta, conflicts: $conflictColumns, updates: $updateColumns);
        $onConflict  = $this->dialect->upsertUpdateClause($conflictColumns, $updateColumns);
        $total       = 0;

        $this->connection->beginTransaction();
        try {
            foreach (array_chunk($entities, $chunkSize) as $chunk) {
                $total += $this->executeChunkUpsert(meta: $meta, chunk: $chunk, cols: $cols, onConflict: $onConflict);
            }
            $this->connection->commit();
            $this->evictClass($meta);
        } catch (\Throwable $e) {
            TransactionRollback::afterFailure($this->connection, $e);
            throw $e;
        }

        return $total;
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * The columns an INSERT writes: the insertable and embedded ones, and the
     * discriminator of a single-table hierarchy.
     *
     * @param list<ColumnMetadata> $cols
     * @return list<string>
     */
    private function insertColumns(ClassMetadata $meta, array $cols): array
    {
        return [
            ...array_map(static fn(ColumnMetadata $col): string => $col->columnName, $cols),
            ...$this->hydrator->embeddedColumnNames($meta),
            ...($meta->discriminator !== null ? [$meta->discriminator->column] : []),
        ];
    }

    /**
     * The entity's row, with its class's discriminator value in a hierarchy.
     *
     * @return array<string, mixed>
     */
    private function insertRow(ClassMetadata $meta, Entity $entity): array
    {
        $row = $this->hydrator->extract($meta, $entity);
        if ($meta->discriminator !== null) {
            $row[$meta->discriminator->column] = $meta->discriminator->resolveValue($meta->class)
                ?? throw InvalidDiscriminatorMapException::atKey(class: $meta->class, key: $meta->discriminator->column);
        }

        return $row;
    }

    /**
     * Rows of the class may have changed: the second-level cache drops them
     * all once the bulk transaction commits.
     */
    private function evictClass(ClassMetadata $meta): void
    {
        if ($meta->isCacheable()) {
            $this->connection->afterCommit(fn() => $this->cache->invalidateClass($meta->identityClass()));
        }
    }

    /**
     * Gives sequence-strategy entities without an id the next values of their
     * sequence; one nextval() per allocationSize ids.
     *
     * @param list<Entity> $entities
     */
    private function assignSequenceIds(ClassMetadata $meta, array $entities): void
    {
        foreach ($entities as $entity) {
            $this->sequences->assign(metadata: $meta, entity: $entity);
        }
    }

    /**
     * @param list<Entity>         $chunk
     * @param list<ColumnMetadata> $cols
     */
    private function executeChunkUpsert(
        ClassMetadata $meta,
        array $chunk,
        array $cols,
        string $onConflict,
    ): int {
        $table           = $meta->qualifiedTable();
        $colNames        = $this->insertColumns(meta: $meta, cols: $cols);
        $rowPlaceholders = [];
        $rowBindingSets  = [];

        foreach ($chunk as $rowIdx => $entity) {
            $rowBindings       = self::rowBindings(row: $this->insertRow(meta: $meta, entity: $entity), columns: $colNames, prefix: "r{$rowIdx}_");
            $rowBindingSets[]  = $rowBindings;
            $rowPlaceholders[] = '(' . implode(', ', self::placeholders($rowBindings)) . ')';
        }

        $bindings = array_merge(...$rowBindingSets);

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES %s %s',
            $table,
            implode(', ', $colNames),
            implode(', ', $rowPlaceholders),
            $onConflict,
        );

        $this->connection->execute($sql, $bindings);
        return count($chunk);
    }

    /**
     * @param list<Entity>         $chunk
     * @param list<ColumnMetadata> $cols
     */
    private function executeChunkInsert(
        ClassMetadata $meta,
        array $chunk,
        array $cols,
    ): int {
        $table           = $meta->qualifiedTable();
        $colNames        = $this->insertColumns(meta: $meta, cols: $cols);
        if ($meta->throughConstructor) {
            return $this->insertPositional(meta: $meta, chunk: $chunk, columns: $colNames);
        }
        $rowPlaceholders = [];
        $rowBindingSets  = [];

        foreach ($chunk as $rowIdx => $entity) {
            $rowBindings       = self::rowBindings(row: $this->insertRow(meta: $meta, entity: $entity), columns: $colNames, prefix: "r{$rowIdx}_");
            $rowBindingSets[]  = $rowBindings;
            $rowPlaceholders[] = '(' . implode(', ', self::placeholders($rowBindings)) . ')';
        }

        $bindings = array_merge(...$rowBindingSets);

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES %s',
            $table,
            implode(', ', $colNames),
            implode(', ', $rowPlaceholders),
        );

        $this->connection->execute($sql, $bindings);
        return count($chunk);
    }

    /**
     * @param list<Entity>         $chunk
     * @param list<ColumnMetadata> $colMetas
     */
    private function executeChunkUpdate(
        ClassMetadata $meta,
        array $chunk,
        array $colMetas,
    ): int {
        $table      = $meta->qualifiedTable();
        $idCol = $meta->idColumn->columnName;

        // Pre-extract each entity's row once — avoids O(entities × columns) hydrator calls.
        $rows = array_map(fn(Entity $entity): array => $this->hydrator->extract($meta, $entity), $chunk);
        $ids  = array_map(static fn(array $row): mixed => $row[$idCol], $rows);

        $bindings    = self::keyed($ids, 'wk_');
        $whereParams = self::placeholders($bindings);
        $setClauses  = [];

        $bindingSets = [$bindings];

        foreach ($colMetas as $colMeta) {
            $colName       = $colMeta->columnName;
            $values        = array_map(static fn(array $row): mixed => $row[$colName] ?? null, $rows);
            $bindingSets[] = self::keyed($ids, "ck_{$colName}_");
            $bindingSets[] = self::keyed($values, "vk_{$colName}_");
            $caseParts = array_map(
                static fn(int $i): string => "WHEN :ck_{$colName}_{$i} THEN :vk_{$colName}_{$i}",
                array_keys($rows),
            );

            // ELSE {colName} prevents NULL on rows not present in the CASE list
            $setClauses[] = "{$colName} = CASE {$idCol} " . implode(' ', $caseParts) . " ELSE {$colName} END";
        }

        $bindings = array_merge(...$bindingSets);
        $sql      = sprintf(
            'UPDATE %s SET %s WHERE %s IN (%s)',
            $table,
            implode(', ', $setClauses),
            $idCol,
            implode(', ', $whereParams),
        );

        $this->connection->execute($sql, $bindings);
        return count($chunk);
    }

    /** @param list<Entity> $chunk */
    private function executeChunkDelete(ClassMetadata $meta, array $chunk): int
    {
        $idCol    = $meta->idColumn->columnName;
        $bindings = self::keyed(
            array_map(fn(Entity $entity): mixed => $this->hydrator->extract($meta, $entity)[$idCol], $chunk),
            'id_',
        );
        $params   = self::placeholders($bindings);

        $sql = sprintf(
            'DELETE FROM %s WHERE %s IN (%s)',
            $meta->qualifiedTable(),
            $idCol,
            implode(', ', $params),
        );

        $this->connection->execute($sql, $bindings);
        return count($chunk);
    }

    /**
     * One row's values for the given columns, under "{$prefix}{column}".
     *
     * @param array<string, mixed> $row
     * @param list<string>         $columns
     * @return array<string, mixed>
     */
    private static function rowBindings(array $row, array $columns, string $prefix): array
    {
        return array_combine(
            array_map(static fn(string $column): string => $prefix . $column, $columns),
            array_map(static fn(string $column): mixed => $row[$column] ?? null, $columns),
        );
    }

    /**
     * The values under "{$prefix}{index}".
     *
     * @param list<mixed> $values
     * @return array<string, mixed>
     */
    private static function keyed(array $values, string $prefix): array
    {
        return array_combine(array_map(static fn(int $i): string => $prefix . $i, array_keys($values)), $values);
    }

    /**
     * ":name" for every binding.
     *
     * @param array<string, mixed> $bindings
     * @return list<string>
     */
    private static function placeholders(array $bindings): array
    {
        return array_map(static fn(string $key): string => ":{$key}", array_keys($bindings));
    }

    /** @param non-empty-list<Entity> $entities */
    private function bulkMetadata(array $entities): ClassMetadata
    {
        $meta = $this->metadata->get($entities[0]::class);
        if ($meta->rlsEnabled) {
            throw TenantBoundaryException::bulkOnScopedTable();
        }
        if ($meta->readOnly || $meta->hasOptimisticLock()) {
            throw UnsafeQueryException::bulkOnVersionedEntity();
        }
        foreach ($entities as $entity) {
            if ($entity::class !== $meta->class || $entity instanceof \KaririCode\ORM\Contract\AggregateRoot) {
                throw UnsafeQueryException::bulkOnMixedEntities();
            }
        }

        return $meta;
    }

    /**
     * @phpstan-assert-if-true ColumnMetadata $column
     * @psalm-assert-if-true ColumnMetadata $column
     */
    private function writable(ClassMetadata $meta, ?ColumnMetadata $column): bool
    {
        return $column !== null && !$column->isId && $column->updatable && !$column->generated && $column->columnName !== $meta->versionColumn;
    }

    /**
     * @param list<string> $conflicts
     * @param list<string> $updates
     */
    private function checkColumns(ClassMetadata $meta, array $conflicts, array $updates): void
    {
        $embedded = $this->hydrator->embeddedColumnNames($meta);
        $insertable = [...array_column($meta->allIdColumns(), 'columnName'), ...array_column($meta->insertableColumns(), 'columnName'), ...$embedded];
        $writable = [...array_column($meta->updatableColumns(), 'columnName'), ...$embedded];
        if (array_diff($conflicts, $insertable) !== [] || array_diff($updates, $writable) !== []) {
            throw UnsafeQueryException::upsertColumnsNotWritable();
        }
    }

    /**
     * The placeholder shape is identical for every row. Positional binds avoid
     * searching a growing set of parameter names on the SQLite driver.
     * @param list<Entity> $chunk
     * @param list<string> $columns
     */
    private function insertPositional(ClassMetadata $meta, array $chunk, array $columns): int
    {
        $tuple = '(' . implode(', ', array_fill(start_index: 0, count: count($columns), value: '?')) . ')';
        $values = [];
        foreach ($chunk as $entity) {
            $row = $this->insertRow($meta, $entity);
            array_push($values, ...array_map(static fn(string $name): mixed => $row[$name], $columns));
        }
        $sql = 'INSERT INTO ' . $meta->qualifiedTable() . ' (' . implode(', ', $columns) . ') VALUES '
            . implode(', ', array_fill(start_index: 0, count: count($chunk), value: $tuple));

        return $this->connection->execute($sql, $values);
    }
}
