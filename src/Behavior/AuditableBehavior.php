<?php

declare(strict_types=1);

namespace KaririCode\ORM\Behavior;

use KaririCode\ORM\Attribute\Auditable;
use KaririCode\ORM\Mapping\ClassMetadata;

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
 * an empty one yields null and no statement. createTableDdl() is
 * PostgreSQL (UUID with gen_random_uuid(), JSONB, TIMESTAMPTZ, a partial
 * index); other databases need their own DDL with the same columns.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none; it returns SQL and bindings for the caller to run.
 *
 * Example:
 *
 *     $insert = (new AuditableBehavior())->buildAuditInsert(
 *         attribute: $meta->auditable, meta: $meta, entityId: 7,
 *         changeMap: ['email' => ['a@x.io', 'b@x.io']], actorId: 'u-1',
 *     );
 *
 * References: SPEC-001 §3.3; ADR-010, ADR-014.
 */
final class AuditableBehavior
{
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
            'audit_created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
        ]];
    }

    /**
     * The audit table's DDL as one script, its statements separated by
     * semicolons (see createTableStatements()).
     */
    public function createTableDdl(string $table): string
    {
        return implode(";\n", $this->createTableStatements($table)) . ';';
    }

    /**
     * The PostgreSQL statements that create the audit table buildAuditInsert()
     * writes to, and its two indexes, one statement each: MigrationGenerator
     * runs them one by one, since a prepared statement holds one command.
     * Index names use the table name without its schema.
     *
     * @return list<string>
     */
    public function createTableStatements(string $table): array
    {
        $name = str_replace(search: '.', replace: '_', subject: $table);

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
