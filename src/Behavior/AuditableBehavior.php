<?php

declare(strict_types=1);

namespace KaririCode\ORM\Behavior;

use KaririCode\ORM\Attribute\Auditable;
use KaririCode\ORM\Mapping\ClassMetadata;

// ── AuditableBehavior ────────────────────────────────────────────────

/**
 * Writes a change-log row to the audit table on every UPDATE.
 *
 * Executes inside the flush transaction (synchronous, atomic with the UPDATE).
 * If the transaction rolls back, the audit row is also rolled back. The row's
 * created_at is computed in PHP and bound, like the soft-delete stamp: SQLite
 * has no NOW() (ADR-010).
 *
 * Audit row schema (matches DDL emitted by MigrationGenerator):
 *   id           UUID NOT NULL DEFAULT gen_random_uuid()
 *   entity_class VARCHAR(255) NOT NULL
 *   entity_id    VARCHAR(255) NOT NULL
 *   actor_id     VARCHAR(255) NULL
 *   changes      JSONB NOT NULL   -- {"column": [before, after], ...}
 *   created_at   TIMESTAMPTZ NOT NULL DEFAULT NOW()
 *
 * ADR-ORM-017 §2.
 */
final class AuditableBehavior
{
    /**
     * Returns the SQL + bindings for one audit-log INSERT.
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
            'audit_created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.u'),
        ]];
    }

    /**
     * Returns the CREATE TABLE DDL for the audit log.
     *
     * Called by MigrationGenerator when #[Auditable] is detected on any entity.
     * Only emitted once regardless of how many entities use it.
     */
    public function createTableDdl(string $table): string
    {
        return <<<SQL
CREATE TABLE IF NOT EXISTS {$table} (
    id           UUID         NOT NULL DEFAULT gen_random_uuid() PRIMARY KEY,
    entity_class VARCHAR(255) NOT NULL,
    entity_id    VARCHAR(255) NOT NULL,
    actor_id     VARCHAR(255),
    changes      JSONB        NOT NULL,
    created_at   TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_{$table}_entity ON {$table} (entity_class, entity_id);
CREATE INDEX IF NOT EXISTS idx_{$table}_actor  ON {$table} (actor_id) WHERE actor_id IS NOT NULL;
SQL;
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
