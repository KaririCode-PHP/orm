<?php

declare(strict_types=1);

namespace KaririCode\ORM\Bulk;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Exception\QueryDefinitionException;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\ColumnMetadata;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Schema\Dialect\PostgreSqlDialect;

// ── BulkOperator ─────────────────────────────────────────────────────

/**
 * Performs bulk INSERT, UPDATE, and DELETE operations in configurable chunks.
 *
 * All operations run inside a single transaction. Chunk size controls the
 * number of rows per SQL statement — smaller chunks reduce lock contention,
 * larger chunks reduce round-trips.
 *
 * Design decisions (ADR-ORM-013):
 * - INSERT: single multi-row INSERT per chunk.
 * - UPDATE: CASE WHEN … ELSE col END pattern — identity ELSE prevents NULL on miss.
 * - DELETE: WHERE id IN (...) per chunk.
 * - Entities must all be of the same class within a single call.
 * - BulkOperator bypasses UnitOfWork and IdentityMap — use for
 *   import/migration scenarios, not for domain operations.
 */
final class BulkOperator
{
    public function __construct(
        private readonly DatabaseConnection       $connection,
        private readonly MetadataRegistry $metadata,
        private readonly ReadonlyHydrator $hydrator,
        private readonly Dialect          $dialect = new PostgreSqlDialect(),
    ) {}

    // ── Public API ───────────────────────────────────────────────────────

    /**
     * Bulk INSERT entities in $chunkSize rows per statement.
     *
     * @param list<Entity> $entities  must all be the same class
     * @return int total rows inserted
     */
    public function insert(array $entities, int $chunkSize = 500): int
    {
        if ($chunkSize < 1) {
            throw QueryDefinitionException::invalidChunkSize();
        }

        if ($entities === []) {
            return 0;
        }

        $meta   = $this->metadata->get($entities[0]::class);
        $cols   = $meta->insertableColumns();

        if ($cols === []) {
            throw QueryDefinitionException::bulkInsertNoColumns($meta->class);
        }

        $total = 0;

        $this->connection->beginTransaction();
        try {
            foreach (array_chunk($entities, $chunkSize) as $chunk) {
                $total += $this->executeChunkInsert($meta, $chunk, $cols);
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            // Guard: a failed COMMIT already ends the transaction server-side; an
            // unconditional rollBack() would throw and mask the original error.
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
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
            throw QueryDefinitionException::invalidChunkSize();
        }

        if ($entities === [] || $columns === []) {
            return 0;
        }

        $meta  = $this->metadata->get($entities[0]::class);

        // CASE WHEN bulk update requires a single scalar PK for the identity column.
        // Composite PKs need multi-column CASE expressions — not supported in V4.x.
        if ($meta->isCompositePk()) {
            throw QueryDefinitionException::compositeKeyNotSupported('BulkOperator::update', $meta->class);
        }

        $total = 0;

        // Validate columns
        $colMetas = [];
        foreach ($columns as $prop) {
            $colMeta = $meta->columnForProperty($prop);
            if ($colMeta === null) {
                throw QueryDefinitionException::unknownProperty($meta->class, $prop);
            }
            $colMetas[] = $colMeta;
        }

        $this->connection->beginTransaction();
        try {
            foreach (array_chunk($entities, $chunkSize) as $chunk) {
                $total += $this->executeChunkUpdate($meta, $chunk, $colMetas);
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            // Guard: a failed COMMIT already ends the transaction server-side; an
            // unconditional rollBack() would throw and mask the original error.
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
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
            throw QueryDefinitionException::invalidChunkSize();
        }

        if ($entities === []) {
            return 0;
        }

        $meta  = $this->metadata->get($entities[0]::class);

        // WHERE id IN (...) requires a single scalar PK.
        if ($meta->isCompositePk()) {
            throw QueryDefinitionException::compositeKeyNotSupported('BulkOperator::delete', $meta->class);
        }

        $total = 0;

        $this->connection->beginTransaction();
        try {
            foreach (array_chunk($entities, $chunkSize) as $chunk) {
                $total += $this->executeChunkDelete($meta, $chunk);
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            // Guard: a failed COMMIT already ends the transaction server-side; an
            // unconditional rollBack() would throw and mask the original error.
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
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
            throw QueryDefinitionException::invalidChunkSize();
        }

        if ($entities === []) {
            return 0;
        }

        if ($conflictColumns === []) {
            throw QueryDefinitionException::upsertNoConflictColumns($this->metadata->get($entities[0]::class)->class);
        }

        $meta    = $this->metadata->get($entities[0]::class);
        $cols    = $meta->insertableColumns();

        if ($cols === []) {
            throw QueryDefinitionException::bulkInsertNoColumns($meta->class);
        }

        // Default: update all insertable columns except the primary key
        if ($updateColumns === null) {
            $idColName    = $meta->idColumn->columnName;
            $updateColumns = array_values(array_map(
                static fn($c) => $c->columnName,
                array_filter($cols, static fn($c) => $c->columnName !== $idColName),
            ));
        }

        $onConflict  = $this->dialect->upsertUpdateClause($conflictColumns, $updateColumns);
        $total       = 0;

        $this->connection->beginTransaction();
        try {
            foreach (array_chunk($entities, $chunkSize) as $chunk) {
                $total += $this->executeChunkUpsert(meta: $meta, chunk: $chunk, cols: $cols, onConflict: $onConflict);
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            // Guard: a failed COMMIT already ends the transaction server-side; an
            // unconditional rollBack() would throw and mask the original error.
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $e;
        }

        return $total;
    }

    // ── Private ──────────────────────────────────────────────────────────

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
        $colNames        = array_map(static fn(ColumnMetadata $col): string => $col->columnName, $cols);
        $rowPlaceholders = [];
        $bindings        = [];

        foreach ($chunk as $rowIdx => $entity) {
            $rowBindings       = self::rowBindings($this->hydrator->extract($meta, $entity), $colNames, "r{$rowIdx}_");
            $bindings          = [...$bindings, ...$rowBindings];
            $rowPlaceholders[] = '(' . implode(', ', self::placeholders($rowBindings)) . ')';
        }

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
        $colNames        = array_map(static fn(ColumnMetadata $col): string => $col->columnName, $cols);
        $rowPlaceholders = [];
        $bindings        = [];

        foreach ($chunk as $rowIdx => $entity) {
            $rowBindings       = self::rowBindings($this->hydrator->extract($meta, $entity), $colNames, "r{$rowIdx}_");
            $bindings          = [...$bindings, ...$rowBindings];
            $rowPlaceholders[] = '(' . implode(', ', self::placeholders($rowBindings)) . ')';
        }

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

        foreach ($colMetas as $colMeta) {
            $colName  = $colMeta->columnName;
            $values   = array_map(static fn(array $row): mixed => $row[$colName] ?? null, $rows);
            $bindings = [...$bindings, ...self::keyed($ids, "ck_{$colName}_"), ...self::keyed($values, "vk_{$colName}_")];
            $caseParts = array_map(
                static fn(int $i): string => "WHEN :ck_{$colName}_{$i} THEN :vk_{$colName}_{$i}",
                array_keys($rows),
            );

            // ELSE {colName} prevents NULL on rows not present in the CASE list
            $setClauses[] = "{$colName} = CASE {$idCol} " . implode(' ', $caseParts) . " ELSE {$colName} END";
        }

        $sql = sprintf(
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
}
