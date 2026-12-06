<?php

declare(strict_types=1);

namespace KaririCode\ORM\Outbox;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Schema\Dialect\PostgreSqlDialect;

// ── OutboxWriter ─────────────────────────────────────────────────────

/**
 * Writes the domain events of a flush to the outbox table, inside the flush
 * transaction: the transactional outbox, so events commit exactly when the
 * entity changes do.
 *
 * One multi-row INSERT of event_id, event_type, payload (the event's public
 * properties as JSON) and occurred_at ('Y-m-d H:i:s.u'), with the dialect's
 * ignore clause on event_id so a replayed event is written once. A relay
 * outside the ORM reads the table, publishes and marks rows processed.
 *
 * Preconditions: orm_outbox exists (in the given schema unless 'public')
 * with at least those four columns and a unique event_id; the ORM ships no
 * DDL for it. The Dialect matches the database: the default PostgreSQL
 * clause, ON CONFLICT … DO NOTHING, also works on SQLite but not on MySQL.
 *
 * Thread-safety: stateless.
 *
 * Side effects: one INSERT on the connection it is given, nothing for an
 * empty list.
 *
 * Example: `new UnitOfWork(..., outbox: new OutboxWriter(dialect: new MySqlDialect()), ...)`
 *
 * References: ADR-002; SPEC-001 §4.1.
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
     * events in one flush cycle (ADR-002).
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
