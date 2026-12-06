<?php

declare(strict_types=1);

namespace KaririCode\ORM\Migration;

use KaririCode\ORM\Attribute\Auditable;
use KaririCode\ORM\Behavior\AuditableBehavior;
use KaririCode\ORM\Exception\MigrationException;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Schema\ColumnDiff;
use KaririCode\ORM\Schema\TableDiff;

// ── MigrationGenerator ───────────────────────────────────────────────

/**
 * Writes a PHP migration class from TableDiffs and auditable entities: the
 * up() and down() statements, each run with DatabaseConnection::execute().
 *
 * up() creates new tables, adds, alters or drops columns, adds indexes,
 * enables RLS with the policies a diff carries, and creates the audit table
 * of each #[Auditable] entity (AuditableBehavior's DDL). down() drops the
 * audit tables, the indexes and new tables, and the added columns; altered
 * and dropped columns are not restored. The class is
 * Migration_{Ymd_His_u} in the given namespace: UTC with microseconds, so
 * two generations of one second differ and versions sort chronologically
 * (after the older Ymd_His ones too). An existing file of that version is
 * never overwritten (MigrationException 5297).
 *
 * Preconditions: the SQL is PostgreSQL's (ALTER COLUMN … TYPE, RLS, the
 * audit DDL); review the file before running it elsewhere.
 *
 * Thread-safety: stateless.
 *
 * Side effects: creates the directory if needed and writes one file.
 *
 * Example:
 *
 *     $path = (new MigrationGenerator())->generate(diffs: $diffs, directory: __DIR__ . '/db');
 *
 * References: ADR-007; SPEC-001 §10.
 */
final class MigrationGenerator
{
    /** @param (\Closure(): \DateTimeImmutable)|null $clock the time a version is taken from; now in UTC when null */
    public function __construct(private readonly ?\Closure $clock = null) {}

    /**
     * Writes one migration file covering the schema diffs and the audit tables
     * of the given #[Auditable] entities.
     *
     * @param list<TableDiff>     $diffs
     * @param string              $directory          where the file is written (created if missing)
     * @param string              $namespace          namespace of the generated class
     * @param list<ClassMetadata> $auditableEntities  entities whose audit tables to create
     * @return string the path of the generated file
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
            mkdir(directory: $directory, permissions: 0755, recursive: true);
        }

        if (file_exists($path)) {
            throw MigrationException::versionTaken($version);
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

        // Emit audit tables for #[Auditable] entities: the table AuditableBehavior writes to
        foreach ($auditableEntities as $meta) {
            if ($meta->auditable !== null) {
                array_push($statements, ...(new AuditableBehavior())->createTableStatements(self::auditTable($meta)));
            }
        }

        return $statements;
    }

    /** The audit table of an #[Auditable] entity, schema-qualified unless 'public'. */
    private static function auditTable(ClassMetadata $meta): string
    {
        $table = $meta->auditable->table ?? '';

        return $meta->schema !== 'public' ? "{$meta->schema}.{$table}" : $table;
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
                $statements[] = 'DROP TABLE IF EXISTS ' . self::auditTable($meta);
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
            if (preg_match(pattern: '/CREATE\s+(?:UNIQUE\s+)?INDEX\s+(\S+)/i', subject: $idx, matches: $m) === 1) {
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
        // Microseconds keep two generations of one second apart; the order stays chronological
        $now = $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $now->format('Ymd_His_u');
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

    public function up(DatabaseConnection \$connection): void
    {
{$upCode}
    }

    public function down(DatabaseConnection \$connection): void
    {
{$downCode}
    }
}
PHP;
    }
}
