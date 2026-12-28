<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Behavior;

use Psr\Clock\ClockInterface;
use KaririCode\ORM\Core\Clock\UtcClock;
use KaririCode\ORM\Attribute\Auditable;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Schema\Dialect\PostgreSqlDialect;

// ── AuditableBehavior ────────────────────────────────────────────────

/**
 * Builds the audit-log statements for #[Auditable] entities: the INSERT one
 * UPDATE writes, and the DDL of the audit table.
 *
 * UnitOfWork calls buildAuditInsert() after each UPDATE of an auditable
 * entity, inside the flush transaction, so the row commits or rolls back
 * with it. created_at is the current instant in UTC ('Y-m-d H:i:s.u')
 * bound like the soft-delete stamp, because SQLite has no NOW(). The actor_id column and
 * its binding are present only when the attribute's withActor is true.
 *
 * Preconditions: changeMap is column => [before, after] and JSON-encodable;
 * an empty one yields null and no statement. createTableStatements() and
 * createTableDdl() write the DDL of the Dialect given, PostgreSQL's by
 * default.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none; it returns SQL and bindings for the caller to run.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Auditable;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Behavior\AuditableBehavior;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Schema\Dialect\SqliteDialect;
 *
 * #[Entity(table: 'users'), Auditable(table: 'users_audit')]
 * final class User implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $audit = new AuditableBehavior();
 * foreach ($audit->createTableStatements('users_audit', new SqliteDialect()) as $ddl) {
 *     $db->execute($ddl);
 * }
 * $meta = (new AttributeReader())->read(User::class);
 * $insert = $audit->buildAuditInsert(
 *     attribute: $meta->auditable,
 *     meta: $meta,
 *     entityId: 7,
 *     changeMap: ['email' => ['ana@old.com', 'ana@new.com']],
 *     actorId: 'u-1',
 * );
 *
 * assert($db->execute($insert['sql'], $insert['bindings']) === 1);
 * ```
 *
 * References: SPEC-001 §3.3; ADR-010, ADR-014.
 *
 * @api
 */
final class AuditableBehavior
{
    /** @param ClockInterface $clock the instant each audit row records; UTC system time by default (ADR-020) */
    public function __construct(
        private readonly ClockInterface $clock = new UtcClock(),
    ) {}

    /**
     * The audit-log INSERT of one UPDATE, as SQL and bindings.
     *
     * Called by UnitOfWork::executeUpdate() when the entity carries #[Auditable].
     *
     * @param  array<string, mixed> $changeMap  column → [before, after]
     * @return array{sql: string, bindings: array<string, mixed>}|null  null when changeMap is empty
     */
    public function buildAuditInsert(
        Auditable    $attribute,
        ClassMetadata $meta,
        mixed        $entityId,
        array        $changeMap,
        ?string      $actorId,
    ): ?array {
        if ($changeMap === []) {
            return null;
        }

        $table   = $attribute->table;
        $changes = json_encode($changeMap, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $actor   = $attribute->withActor ? ['audit_actor' => $actorId] : [];

        // :audit_changes is bound as a string — the DB column (JSONB/JSON/TEXT)
        // accepts the serialized JSON without an explicit cast on any dialect.
        // The actor is bound only when its column is written: PDO refuses a
        // binding the statement does not name.
        $sql = sprintf(
            'INSERT INTO %s (entity_class, entity_id%s, changes, created_at) VALUES (:audit_class, :audit_id%s, :audit_changes, :audit_created_at)',
            $table,
            $actor !== [] ? ', actor_id' : '',
            $actor !== [] ? ', :audit_actor' : '',
        );

        return ['sql' => $sql, 'bindings' => [
            'audit_class'      => $meta->class,
            'audit_id'         => self::idString($entityId),
            ...$actor,
            'audit_changes'    => $changes,
            'audit_created_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
        ]];
    }

    /**
     * The audit table's DDL as one script, its statements separated by
     * semicolons (see createTableStatements()).
     */
    public function createTableDdl(string $table, Dialect $dialect = new PostgreSqlDialect()): string
    {
        return implode(";\n", $this->createTableStatements($table, $dialect)) . ';';
    }

    /**
     * The statements that create the audit table buildAuditInsert() writes
     * to, and its two indexes, one statement each: MigrationGenerator runs
     * them one by one, since a prepared statement holds one command. Index
     * names use the table name without its schema. PostgreSQL gets a UUID
     * id, JSONB, TIMESTAMPTZ and a partial actor index; MySQL an
     * AUTO_INCREMENT id, JSON and DATETIME(6); SQLite an INTEGER PRIMARY
     * KEY and TEXT.
     *
     * @return list<string>
     */
    public function createTableStatements(string $table, Dialect $dialect = new PostgreSqlDialect()): array
    {
        $name = str_replace(search: '.', replace: '_', subject: $table);

        return match ($dialect->driverName()) {
            'mysql'  => [
                "CREATE TABLE IF NOT EXISTS {$table} (id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, entity_class VARCHAR(255) NOT NULL, entity_id VARCHAR(255) NOT NULL, actor_id VARCHAR(255) NULL, changes JSON NOT NULL, created_at DATETIME(6) NOT NULL)",
                "CREATE INDEX idx_{$name}_entity ON {$table} (entity_class, entity_id)",
                "CREATE INDEX idx_{$name}_actor ON {$table} (actor_id)",
            ],
            'sqlite' => [
                "CREATE TABLE IF NOT EXISTS {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT, entity_class TEXT NOT NULL, entity_id TEXT NOT NULL, actor_id TEXT NULL, changes TEXT NOT NULL, created_at TEXT NOT NULL)",
                "CREATE INDEX IF NOT EXISTS idx_{$name}_entity ON {$table} (entity_class, entity_id)",
                "CREATE INDEX IF NOT EXISTS idx_{$name}_actor ON {$table} (actor_id) WHERE actor_id IS NOT NULL",
            ],
            default  => self::postgreSqlTableStatements(table: $table, name: $name),
        };
    }

    /** @return list<string> */
    private static function postgreSqlTableStatements(string $table, string $name): array
    {
        return [
            <<<SQL
CREATE TABLE IF NOT EXISTS {$table} (
    id           UUID         NOT NULL DEFAULT gen_random_uuid() PRIMARY KEY,
    entity_class VARCHAR(255) NOT NULL,
    entity_id    VARCHAR(255) NOT NULL,
    actor_id     VARCHAR(255),
    changes      JSONB        NOT NULL,
    created_at   TIMESTAMPTZ  NOT NULL DEFAULT NOW()
)
SQL,
            "CREATE INDEX IF NOT EXISTS idx_{$name}_entity ON {$table} (entity_class, entity_id)",
            "CREATE INDEX IF NOT EXISTS idx_{$name}_actor ON {$table} (actor_id) WHERE actor_id IS NOT NULL",
        ];
    }

    /** A composite identity as JSON, a single one as its string form. */
    private static function idString(mixed $id): string
    {
        if (is_array($id)) {
            return json_encode($id, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }

        return is_scalar($id) ? (string) $id : '';
    }
}
