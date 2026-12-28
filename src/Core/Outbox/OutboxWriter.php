<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Outbox;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Core\Hydration\TypeConverter\DateTimeImmutableConverter;
use KaririCode\ORM\Core\Schema\Dialect\DialectResolver;
use KaririCode\ORM\Exception\InvalidIdentifierException;
use KaririCode\ORM\Exception\NoActiveTransactionException;
use KaririCode\ORM\Exception\OutboxEventConflictException;

// ── OutboxWriter ─────────────────────────────────────────────────────

/**
 * Writes the domain events of a flush to the outbox table, inside the flush
 * transaction: the transactional outbox, so events commit exactly when the
 * entity changes do.
 *
 * One multi-row INSERT of event_id, event_type, payload (the event's public
 * properties as JSON) and occurred_at (UTC, 'Y-m-d H:i:s.u'), with the dialect's
 * ignore clause on event_id, then confirms that a replay has the same type
 * and JSON payload. A relay
 * outside the ORM reads the table, publishes and marks rows processed.
 *
 * Preconditions: orm_outbox exists (in the given schema unless 'public')
 * with at least those four columns and a unique event_id; the ORM ships no
 * DDL for it. Without a Dialect the connection's driver picks one
 * (DialectResolver): ON CONFLICT … DO NOTHING on PostgreSQL and SQLite,
 * ON DUPLICATE KEY UPDATE on MySQL.
 *
 * Thread-safety: stateless.
 *
 * Side effects: one INSERT and, when needed, one batched verification read.
 * An empty list has no side effects.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\DomainEvent;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Outbox\OutboxWriter;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE orm_outbox
 *     (event_id TEXT PRIMARY KEY, event_type TEXT, payload TEXT, occurred_at TEXT)');
 * $event = new class implements DomainEvent {
 *     public string $eventId = 'evt-1';
 *     public string $eventType = 'order.paid';
 *     public DateTimeImmutable $occurredAt {
 *         get => new DateTimeImmutable('2026-12-06 10:00 UTC');
 *     }
 * };
 *
 * $db->beginTransaction();   // the flush does this around the entity writes
 * (new OutboxWriter())->writeAll($db, [$event]);
 * $db->commit();
 *
 * assert($db->fetchOne('SELECT event_type FROM orm_outbox') === ['event_type' => 'order.paid']);
 * ```
 *
 * References: ADR-002; SPEC-001 §4.1.
 *
 * @api
 */
final class OutboxWriter
{
    private const TABLE = 'orm_outbox';

    public function __construct(
        private readonly string $schema = 'public',
        private readonly ?Dialect $dialect = null,
        private readonly DateTimeImmutableConverter $dates = new DateTimeImmutableConverter(),
    ) {}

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

        if (!$connection->inTransaction()) {
            throw NoActiveTransactionException::requiredForOutbox();
        }

        $table = $this->tableName();

        $rows     = [];
        $bindings = [];

        foreach ($events as $i => $event) {
            $rows[] = "(:event_id_{$i}, :event_type_{$i}, :payload_{$i}, :occurred_at_{$i})";

            $bindings["event_id_{$i}"]    = $event->eventId;
            $bindings["event_type_{$i}"]  = $event->eventType;
            $bindings["payload_{$i}"]     = OutboxEnvelope::payload($event);
            $bindings["occurred_at_{$i}"] = $this->dates->toDb($event->occurredAt);
        }

        $driver = $connection->driverName();
        $dialect = $this->dialect ?? DialectResolver::forDriver($driver);
        $upsert  = $dialect->upsertIgnoreClause('event_id') ?? '';

        $sql = "INSERT INTO {$table} (event_id, event_type, payload, occurred_at) VALUES "
            . implode(', ', $rows)
            . ($upsert !== '' ? " {$upsert}" : '');

        $inserted = $connection->execute($sql, $bindings);
        if ($upsert !== '' && self::needsVerification(driver: $driver, inserted: $inserted, expected: count($events))) {
            $this->verifyStoredEvents(connection: $connection, lockingRead: $driver === 'mysql', events: $events, bindings: $bindings);
        }
    }

    private function tableName(): string
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $this->schema) !== 1) {
            throw InvalidIdentifierException::given();
        }
        return $this->schema === 'public'
            ? self::TABLE
            : "{$this->schema}." . self::TABLE;
    }

    private static function needsVerification(string $driver, int $inserted, int $expected): bool
    {
        // MySQL/MariaDB can report an unchanged duplicate as an affected row
        // (FOUND_ROWS). Only PostgreSQL and SQLite can use the insert-count shortcut.
        return $inserted !== $expected || !in_array(needle: $driver, haystack: ['pgsql', 'sqlite'], strict: true);
    }

    /**
     * @param list<DomainEvent> $events
     * @param array<string, string|null> $bindings
     */
    private function verifyStoredEvents(DatabaseConnection $connection, bool $lockingRead, array $events, array $bindings): void
    {
        $ids = [];
        foreach ($events as $i => $event) {
            $ids["event_id_{$i}"] = $event->eventId;
        }
        $slots = implode(', ', array_map(static fn(string $key): string => ':' . $key, array_keys($ids)));
        // The locking read on InnoDB sees the current row even in REPEATABLE READ,
        // where a prior consistent read could hide a concurrently committed winner.
        $lock = $lockingRead ? ' FOR UPDATE' : '';
        $table = $this->tableName();
        $stored = [];
        foreach ($connection->fetchAll("SELECT event_id, event_type, payload FROM {$table} WHERE event_id IN ({$slots}){$lock}", $ids) as $row) {
            if (isset($row['event_id']) && is_string($row['event_id'])) {
                $stored[':' . $row['event_id']] = $row;
            }
        }

        foreach ($events as $i => $event) {
            self::verifyEnvelope(row: $stored[':' . $event->eventId] ?? [], type: $event->eventType, payload: $bindings["payload_{$i}"]);
        }
    }

    /** @param array<string, mixed> $row */
    private static function verifyEnvelope(array $row, string $type, ?string $payload): void
    {
        $storedPayload = $row['payload'] ?? null;
        if ($payload === null || ($row['event_type'] ?? null) !== $type || !is_string($storedPayload)) {
            throw OutboxEventConflictException::identityMismatch();
        }
        try {
            $equivalent = OutboxEnvelope::equivalent($payload, $storedPayload);
        } catch (\JsonException) {
            throw OutboxEventConflictException::identityMismatch();
        }
        if (!$equivalent) {
            throw OutboxEventConflictException::identityMismatch();
        }
    }
}
