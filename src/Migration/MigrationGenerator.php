<?php

declare(strict_types=1);

namespace KaririCode\ORM\Migration;

use KaririCode\ORM\Attribute\Auditable;
use KaririCode\ORM\Exception\MigrationException;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Schema\ColumnDiff;
use KaririCode\ORM\Schema\TableDiff;

// ── MigrationGenerator ───────────────────────────────────────────────

/**
 * Generates PHP migration class files from a list of TableDiff objects.
 *
 * Each generated file implements the Migration interface and contains:
 * - up():   CREATE TABLE / ALTER TABLE ADD COLUMN / ALTER TABLE MODIFY COLUMN
 *           + ENABLE ROW LEVEL SECURITY + CREATE POLICY (if rlsEnabled)
 * - down():  DROP TABLE / ALTER TABLE DROP COLUMN (reverse operations)
 *
 * KaririCode differentiator: automatically emits RLS enable + tenant policy
 * SQL for entities with rlsEnabled: true — no other PHP ORM does this.
 */
final class MigrationGenerator
{
    /**
     * Generates a PHP migration file for the given diffs.
     *
     * @param list<TableDiff> $diffs
     * @param string          $directory  absolute path where file should be written
     * @param string          $namespace  PHP namespace for the generated class (default: App\Migration)
     * @return string  path to the generated file
     */
    /**
     * Generates migration files covering both schema diffs and audit tables for
     * entities carrying #[Auditable] (one audit table per entity, created once).
     *
     * @param list<TableDiff>       $diffs
     * @param list<ClassMetadata>   $auditableEntities  entities to emit audit tables for
     */
    public function generate(
        array  $diffs,
        string $directory,
        string $namespace          = 'App\\Migration',
        array  $auditableEntities  = [],
    ): string {
        if ($diffs === [] && $auditableEntities === []) {
            throw MigrationException::nothingToGenerate();
        }

        $version     = $this->makeVersion();
        $className   = "Migration_{$version}";
        $description = $this->buildDescription($diffs);
        $upSql       = $this->buildUpSql($diffs, $auditableEntities);
        $downSql     = $this->buildDownSql($diffs, $auditableEntities);
        $upCode      = $this->sqlToPhp($upSql, '        ');
        $downCode    = $this->sqlToPhp($downSql, '        ');

        $content = $this->renderTemplate(
            migration: ['className' => $className, 'version' => $version, 'description' => $description, 'namespace' => $namespace],
            upCode: $upCode,
            downCode: $downCode,
        );
        $path    = rtrim($directory, '/') . "/{$className}.php";

        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        file_put_contents($path, $content);

        return $path;
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * @param list<TableDiff>     $diffs
     * @param list<ClassMetadata> $auditableEntities
     * @return list<string>
     */
    private function buildUpSql(array $diffs, array $auditableEntities = []): array
    {
        $statements = [];

        foreach ($diffs as $diff) {
            if ($diff->isNew) {
                $statements[] = $this->buildCreateTable($diff);
            } else {
                foreach ($diff->columnChanges as $change) {
                    $statements[] = $this->buildAlterColumn($diff->tableName, $change);
                }
            }

            foreach ($diff->indexesToAdd as $idx) {
                $statements[] = $idx;
            }

            if ($diff->rlsEnabled) {
                foreach ($diff->rlsPolicies as $policy) {
                    $statements[] = $policy;
                }
            }
        }

        // Emit audit tables for #[Auditable] entities
        foreach ($auditableEntities as $meta) {
            if ($meta->auditable !== null) {
                $statements[] = $this->buildAuditTableDdl($meta);
            }
        }

        return $statements;
    }

    /**
     * Generates CREATE TABLE DDL for the audit log table of an #[Auditable] entity.
     *
     * Audit table schema:
     *   id            BIGSERIAL PRIMARY KEY
     *   entity_id     TEXT NOT NULL           (serialized PK of audited entity)
     *   changed_by    TEXT                    (actor ID, nullable)
     *   changed_at    TIMESTAMPTZ NOT NULL DEFAULT now()
     *   change_type   TEXT NOT NULL           ('insert' | 'update' | 'delete')
     *   changes       JSONB NOT NULL          (column-level diff)
     */
    private function buildAuditTableDdl(ClassMetadata $meta): string
    {
        $auditTable = $meta->auditable->table ?? ($meta->table . '_audit_log');
        $schema     = $meta->schema;
        $qualified  = ($schema !== 'public') ? "{$schema}.{$auditTable}" : $auditTable;

        return <<<SQL
CREATE TABLE IF NOT EXISTS {$qualified} (
    id          BIGSERIAL PRIMARY KEY,
    entity_id   TEXT NOT NULL,
    changed_by  TEXT,
    changed_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    change_type TEXT NOT NULL,
    changes     JSONB NOT NULL
)
SQL;
    }

    /**
     * @param list<TableDiff>     $diffs
     * @param list<ClassMetadata> $auditableEntities
     * @return list<string>
     */
    private function buildDownSql(array $diffs, array $auditableEntities = []): array
    {
        // Drop audit tables first (they may have FKs pointing at the main tables)
        $statements = $this->dropAuditTables($auditableEntities);

        // Reverse order for down migrations
        foreach (array_reverse($diffs) as $diff) {
            array_push($statements, ...$this->reverseDiff($diff));
        }

        return $statements;
    }

    /**
     * @param list<ClassMetadata> $auditableEntities
     * @return list<string>
     */
    private function dropAuditTables(array $auditableEntities): array
    {
        $statements = [];
        foreach (array_reverse($auditableEntities) as $meta) {
            if ($meta->auditable !== null) {
                $auditTable = $meta->auditable->table;
                $schema     = $meta->schema;
                $qualified  = ($schema !== 'public') ? "{$schema}.{$auditTable}" : $auditTable;
                $statements[] = "DROP TABLE IF EXISTS {$qualified}";
            }
        }

        return $statements;
    }

    /**
     * The statements that undo one diff: its indexes, then the table (new
     * tables) or the added columns; modify and drop reversals are omitted
     * (irreversible by default).
     *
     * @return list<string>
     */
    private function reverseDiff(TableDiff $diff): array
    {
        $statements = [];
        foreach (array_reverse($diff->indexesToAdd) as $idx) {
            // Extract index name for DROP
            if (preg_match('/CREATE\s+(?:UNIQUE\s+)?INDEX\s+(\S+)/i', $idx, $m) === 1) {
                $statements[] = "DROP INDEX IF EXISTS {$m[1]}";
            }
        }

        if ($diff->isNew) {
            $statements[] = "DROP TABLE IF EXISTS {$diff->tableName}";

            return $statements;
        }

        foreach (array_reverse($diff->columnChanges) as $change) {
            if ($change->isAdd()) {
                $statements[] = "ALTER TABLE {$diff->tableName} DROP COLUMN IF EXISTS {$change->columnName}";
            }
        }

        return $statements;
    }

    private function buildCreateTable(TableDiff $diff): string
    {
        $cols = [];
        foreach ($diff->columnChanges as $change) {
            $nullable = $change->toNullable ? '' : ' NOT NULL';
            $cols[]   = "    {$change->columnName} {$change->toType}{$nullable}";
        }

        return sprintf(
            "CREATE TABLE %s (\n%s\n)",
            $diff->tableName,
            implode(",\n", $cols),
        );
    }

    private function buildAlterColumn(string $table, ColumnDiff $change): string
    {
        if ($change->isAdd()) {
            $nullable = $change->toNullable ? '' : ' NOT NULL';
            return "ALTER TABLE {$table} ADD COLUMN {$change->columnName} {$change->toType}{$nullable}";
        }

        if ($change->isModify()) {
            return "ALTER TABLE {$table} ALTER COLUMN {$change->columnName} TYPE {$change->toType}";
        }

        return "ALTER TABLE {$table} DROP COLUMN IF EXISTS {$change->columnName}";
    }

    /** @param list<string> $statements */
    private function sqlToPhp(array $statements, string $indent): string
    {
        if ($statements === []) {
            return "{$indent}// No changes";
        }

        $lines = [];
        foreach ($statements as $stmt) {
            // Multi-line SQL — indent continuation lines
            $escaped = addcslashes($stmt, "'\\");
            $lines[] = "{$indent}\$connection->execute('{$escaped}', []);";
        }

        return implode("\n", $lines);
    }

    /** @param list<TableDiff> $diffs */
    private function buildDescription(array $diffs): string
    {
        $parts = [];
        foreach ($diffs as $diff) {
            if ($diff->isNew) {
                $parts[] = "Create {$diff->tableName}";
            } else {
                $count   = count($diff->columnChanges);
                $parts[] = "Alter {$diff->tableName} ({$count} column change(s))";
            }
        }
        return implode('; ', $parts);
    }

    private function makeVersion(): string
    {
        return (new \DateTimeImmutable())->format('Ymd_His');
    }

    /** @param array{className: string, version: string, description: string, namespace: string} $migration */
    private function renderTemplate(array $migration, string $upCode, string $downCode): string
    {
        ['className' => $className, 'version' => $version, 'description' => $description, 'namespace' => $namespace] = $migration;

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Migration\Migration;

/**
 * {$description}
 *
 * Generated by KaririCode\\ORM\\Migration\\MigrationGenerator.
 * Review before applying to production.
 */
final class {$className} implements Migration
{
    public function version(): string
    {
        return '{$version}';
    }

    public function description(): string
    {
        return '{$description}';
    }

    public function up(Connection \$connection): void
    {
{$upCode}
    }

    public function down(Connection \$connection): void
    {
{$downCode}
    }
}
PHP;
    }
}
