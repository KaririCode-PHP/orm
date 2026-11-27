<?php

declare(strict_types=1);

namespace KaririCode\ORM\Outbox;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Schema\Dialect\PostgreSqlDialect;

// ── OutboxWriter ─────────────────────────────────────────────────────

/**
 * Persists domain events to the outbox table within the flush transaction.
 *
 * The transactional outbox pattern guarantees at-least-once event delivery:
 * events are written in the same DB transaction as the entity changes.
 * A separate relay process (e.g. KaririCode\DataFlow pipeline) reads the
 * outbox and publishes events to Kafka/EventDispatcher, then marks them
 * as processed (ADR-ORM-002 §3).
 *
 * The DDL schema below is the canonical contract for PostgreSQL. When using
 * a different Dialect, replace JSONB → JSON/TEXT and TIMESTAMPTZ → DATETIME/TEXT
 * as appropriate. The MigrationGenerator will emit the correct types when the
 * Dialect is injected.
 *
 * Table contract (PostgreSQL canonical):
 *
 *   CREATE TABLE IF NOT EXISTS orm_outbox (
 *       id          UUID PRIMARY KEY DEFAULT gen_random_uuid(),
 *       event_id    TEXT        NOT NULL UNIQUE,
 *       event_type  TEXT        NOT NULL,
 *       payload     JSONB       NOT NULL,
 *       occurred_at TIMESTAMPTZ NOT NULL,
 *       processed   BOOL        NOT NULL DEFAULT FALSE,
 *       created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
 *   );
 *   CREATE INDEX idx_outbox_unprocessed ON orm_outbox (processed, created_at)
 *       WHERE processed = FALSE;
 */
final class OutboxWriter
{
    private const TABLE = 'orm_outbox';

    private readonly Dialect $dialect;

    public function __construct(
        private readonly string $schema = 'public',
        ?Dialect $dialect = null,
    ) {
        $this->dialect = $dialect ?? new PostgreSqlDialect();
    }

    /**
     * Inserts all given events in a single multi-row INSERT.
     *
     * Uses the dialect's upsertIgnoreClause() for idempotent insertion.
     * Falls back to plain INSERT when the dialect does not support upsert
     * (event_id uniqueness must then be enforced at the application level).
     *
     * Bulk insertion reduces round-trips when aggregates produce multiple
     * events in one flush cycle (ADR-ORM-002 §4 — batch insert).
     *
     * @param list<DomainEvent> $events
     */
    public function writeAll(DatabaseConnection $connection, array $events): void
    {
        if ($events === []) {
            return;
        }

        $table    = $this->schema === 'public'
            ? self::TABLE
            : "{$this->schema}." . self::TABLE;

        $rows     = [];
        $bindings = [];

        foreach ($events as $i => $event) {
            $rows[] = "(:event_id_{$i}, :event_type_{$i}, :payload_{$i}, :occurred_at_{$i})";

            $bindings["event_id_{$i}"]    = $event->eventId;
            $bindings["event_type_{$i}"]  = $event->eventType;
            $bindings["payload_{$i}"]     = json_encode(
                $event,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
            );
            $bindings["occurred_at_{$i}"] = $event->occurredAt->format('Y-m-d H:i:s.u');
        }

        $upsert = $this->dialect->upsertIgnoreClause('event_id') ?? '';

        $sql = "INSERT INTO {$table} (event_id, event_type, payload, occurred_at) VALUES "
            . implode(', ', $rows)
            . ($upsert !== '' ? " {$upsert}" : '');

        $connection->execute($sql, $bindings);
    }
}
