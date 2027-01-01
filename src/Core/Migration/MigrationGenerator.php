<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Migration;

use KaririCode\ORM\Attribute\Auditable;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Core\Behavior\AuditableBehavior;
use KaririCode\ORM\Core\Clock\UtcClock;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Schema\ColumnDiff;
use KaririCode\ORM\Core\Schema\Dialect\PostgreSqlDialect;
use KaririCode\ORM\Core\Schema\GeneratedFile;
use KaririCode\ORM\Core\Schema\TableDiff;
use KaririCode\ORM\Exception\MigrationFileNotWrittenException;
use KaririCode\ORM\Exception\MigrationVersionTakenException;
use KaririCode\ORM\Exception\NothingToGenerateException;
use Psr\Clock\ClockInterface;

// ── MigrationGenerator ───────────────────────────────────────────────

/**
 * Writes a PHP migration class from TableDiffs and auditable entities: the
 * up() and down() statements, each run with DatabaseConnection::execute().
 *
 * up() creates new tables (the id sequence first, the identity column in
 * the Dialect's form, the primary key), adds, alters or drops columns, adds
 * indexes, enables RLS with the policies a diff carries, and creates the
 * audit table of each #[Auditable] entity (AuditableBehavior's DDL for the
 * Dialect). down() drops the audit tables, the indexes, new tables with
 * their sequences, and the added columns; altered and dropped columns are
 * not restored. A type change the Dialect cannot make in place (SQLite)
 * becomes a TODO comment in up(). The class is
 * Migration_{Ymd_His_u} in the given namespace: UTC with microseconds, so
 * two generations of one second differ and versions sort chronologically
 * (after the older Ymd_His ones too). An existing file of that version is
 * never overwritten (MigrationVersionTakenException).
 *
 * Preconditions: the Dialect is the target database's (PostgreSQL when
 * none is given); RLS policies are PostgreSQL's and come only from a
 * PostgreSQL comparison. Review the file before running it.
 *
 * Thread-safety: stateless.
 *
 * Side effects: creates the directory if needed and writes one file.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Migration\MigrationGenerator;
 * use KaririCode\ORM\Core\Schema\ColumnDiff;
 * use KaririCode\ORM\Core\Schema\Dialect\SqliteDialect;
 * use KaririCode\ORM\Core\Schema\TableDiff;
 *
 * $diff = new TableDiff(
 *     tableName: 'orders',
 *     isNew: false,
 *     columnChanges: [new ColumnDiff('note', 'add', toType: 'TEXT', toNullable: true)],
 * );
 * $path = sys_get_temp_dir() . '/orm-generated-' . getmypid();
 * $file = (new MigrationGenerator(dialect: new SqliteDialect()))->generate([$diff], $path);
 * $code = file_get_contents($file);
 * unlink($file);
 * rmdir($path);
 *
 * assert(str_contains($code, "execute('ALTER TABLE orders ADD COLUMN note TEXT', [])"));
 * ```
 *
 * References: ADR-007, ADR-018; SPEC-001 §10.
 *
 * @api
 */
final class MigrationGenerator
{
    /** Marks a statement that is a note for the reader, written as a comment */
    private const string COMMENT = '-- ';

    /**
     * @param ClockInterface $clock   the time a version is taken from, in UTC; the system time by default
     * @param Dialect        $dialect the database the statements are written for
     */
    public function __construct(
        private readonly ClockInterface $clock = new UtcClock(),
        private readonly Dialect        $dialect = new PostgreSqlDialect(),
    ) {}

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
            throw NothingToGenerateException::noDifferences();
        }

        $version     = $this->makeVersion();
        $className   = "Migration_{$version}";
        $description = $this->buildDescription($diffs);
        $upSql       = $this->buildUpSql($diffs, $auditableEntities);
        $downSql     = $this->buildDownSql($diffs, $auditableEntities);
        $upCode      = $this->sqlToPhp($upSql, '        ');
        $downCode    = $this->sqlToPhp($downSql, '        ');

        return $this->write(
            migration: ['className' => $className, 'version' => $version, 'description' => $description, 'namespace' => $namespace],
            upCode: $upCode,
            downCode: $downCode,
            directory: $directory,
        );
    }

    /**
     * Writes one migration file whose up() and down() the developer fills in,
     * as make:migration does.
     *
     * @param string $description what the migration does, such as "Create the users table"
     * @param string $directory   where the file is written (created if missing)
     * @param string $namespace   namespace of the generated class
     * @return string the path of the generated file
     *
     * @throws MigrationVersionTakenException 5297 when a file of the same version exists
     */
    public function blank(string $description, string $directory, string $namespace = 'App\\Migration'): string
    {
        $version = $this->makeVersion();

        return $this->write(
            migration: ['className' => "Migration_{$version}", 'version' => $version, 'description' => addcslashes($description, "'\\"), 'namespace' => $namespace],
            upCode: "        // \$connection->execute('CREATE TABLE ...');\n",
            downCode: "        // \$connection->execute('DROP TABLE ...');\n",
            directory: $directory,
        );
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * @param list<TableDiff>     $diffs
     * @param list<ClassMetadata> $auditableEntities
     * @return list<string>
     */
    private function buildUpSql(array $diffs, array $auditableEntities = []): array
    {
        $parts = [];

        foreach ($diffs as $diff) {
            $parts[] = $diff->isNew ? $this->createStatements($diff) : $this->alterStatements($diff);
            $parts[] = $diff->indexesToAdd;
            $parts[] = $diff->rlsEnabled ? $diff->rlsPolicies : [];
        }

        $statements = array_merge(...$parts);

        // Emit audit tables for #[Auditable] entities: the table AuditableBehavior writes to
        foreach ($auditableEntities as $meta) {
            if ($meta->auditable !== null) {
                array_push($statements, ...(new AuditableBehavior())->createTableStatements(self::auditTable($meta), $this->dialect));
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
            if (preg_match(pattern: '/CREATE\s+(?:UNIQUE\s+)?INDEX\s+(?:IF\s+NOT\s+EXISTS\s+)?(\S+)/i', subject: $idx, matches: $m) === 1) {
                $statements[] = $this->dialect->dropIndexSql($diff->tableName, $m[1]);
            }
        }

        if ($diff->isNew) {
            $statements[] = "DROP TABLE IF EXISTS {$diff->tableName}";
            $sequence     = $diff->sequenceName !== null ? $this->dialect->dropSequenceSql($diff->sequenceName) : null;
            if ($sequence !== null) {
                $statements[] = $sequence;
            }

            return $statements;
        }

        foreach (array_reverse($diff->columnChanges) as $change) {
            if ($change->isAdd()) {
                $statements[] = $this->dialect->dropColumnSql($diff->tableName, $change->columnName);
            }
        }

        return $statements;
    }

    /**
     * A new table: its id sequence, where the Dialect has sequences, then the table.
     *
     * @return list<string>
     */
    private function createStatements(TableDiff $diff): array
    {
        $sequence = $diff->sequenceName !== null ? $this->dialect->createSequenceSql($diff->sequenceName, $diff->sequenceIncrement) : null;

        return [...($sequence !== null ? [$sequence] : []), $this->buildCreateTable($diff)];
    }

    /** @return list<string> */
    private function alterStatements(TableDiff $diff): array
    {
        return array_map(fn(ColumnDiff $change): string => $this->buildAlterColumn($diff->tableName, $change), $diff->columnChanges);
    }

    /** CREATE TABLE with the identity column in the Dialect's form and the primary key. */
    private function buildCreateTable(TableDiff $diff): string
    {
        $cols = [];
        foreach ($diff->columnChanges as $change) {
            $type   = (string) $change->toType;
            $cols[] = '    ' . ($change->columnName === $diff->identityColumn
                ? $this->dialect->identityColumnSql($change->columnName, $type)
                : $change->columnName . ' ' . $type . ($change->toNullable ? '' : ' NOT NULL'));
        }

        // SQLite declares its identity column as the key itself
        $inlineKey = array_filter($cols, static fn(string $col): bool => str_contains($col, 'PRIMARY KEY')) !== [];
        if ($diff->primaryKey !== [] && !$inlineKey) {
            $cols[] = '    PRIMARY KEY (' . implode(', ', $diff->primaryKey) . ')';
        }

        return sprintf(
            "CREATE TABLE %s (\n%s\n)",
            $diff->tableName,
            implode(",\n", $cols),
        );
    }

    /** A modify the Dialect cannot do in place becomes a comment in the migration. */
    private function buildAlterColumn(string $table, ColumnDiff $change): string
    {
        if ($change->isAdd()) {
            $nullable = $change->toNullable ? '' : ' NOT NULL';
            return "ALTER TABLE {$table} ADD COLUMN {$change->columnName} {$change->toType}{$nullable}";
        }

        if ($change->isModify()) {
            return $this->dialect->alterColumnTypeSql(table: $table, column: $change->columnName, type: (string) $change->toType, nullable: $change->toNullable)
                ?? self::COMMENT . "{$table}.{$change->columnName}: change the type to {$change->toType} by rebuilding the table";
        }

        return $this->dialect->dropColumnSql($table, $change->columnName);
    }

    /** @param list<string> $statements */
    private function sqlToPhp(array $statements, string $indent): string
    {
        if ($statements === []) {
            return "{$indent}// No changes";
        }

        $lines = [];
        foreach ($statements as $stmt) {
            if (str_starts_with($stmt, self::COMMENT)) {
                $lines[] = $indent . '// TODO ' . substr($stmt, strlen(self::COMMENT));
                continue;
            }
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

    /** @param array{className: string, version: string, description: string, namespace: string} $migration */
    private function write(array $migration, string $upCode, string $downCode, string $directory): string
    {
        $content = $this->renderTemplate(migration: $migration, upCode: $upCode, downCode: $downCode);
        $name    = "{$migration['className']}.php";

        if (file_exists(rtrim($directory, '/') . '/' . $name)) {
            throw MigrationVersionTakenException::forVersion($migration['version']);
        }

        return GeneratedFile::write(directory: $directory, name: $name, content: $content)
            ?? throw MigrationFileNotWrittenException::inDirectory($directory, $migration['version']);
    }

    private function makeVersion(): string
    {
        // Microseconds keep two generations of one second apart; the order stays chronological
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));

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
use KaririCode\ORM\Core\Migration\Migration;

/**
 * {$description}
 *
 * Generated by KaririCode\\ORM\\Core\\Migration\\MigrationGenerator.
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
