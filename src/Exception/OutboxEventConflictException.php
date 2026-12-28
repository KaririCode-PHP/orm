<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConflictException as ConflictBase;

/**
 * An outbox identifier cannot be confirmed to designate the submitted event.
 *
 * Family Conflict; code 5240.
 *
 * Preconditions: an existing ID must have the same event type and JSON payload.
 * Thread-safety: immutable once built.
 * Side effects: none; deliberately exposes neither the ID nor either payload.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\DomainEvent;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Outbox\OutboxWriter;
 * use KaririCode\ORM\Exception\OrmCode;
 * use KaririCode\ORM\Exception\OutboxEventConflictException;
 *
 * final class OrderPaid implements DomainEvent
 * {
 *     public string $eventId = 'evt-1';
 *     public string $eventType = 'order.paid';
 *     public DateTimeImmutable $occurredAt {
 *         get => new DateTimeImmutable('2026-12-06 10:00 UTC');
 *     }
 *     public function __construct(public int $cents) {}
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE orm_outbox
 *     (event_id TEXT PRIMARY KEY, event_type TEXT, payload TEXT, occurred_at TEXT)');
 * $outbox = new OutboxWriter();
 * $db->beginTransaction();
 * $outbox->writeAll($db, [new OrderPaid(cents: 990)]);
 *
 * try {
 *     $outbox->writeAll($db, [new OrderPaid(cents: 100)]);   // same id, other data
 * } catch (OutboxEventConflictException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::OutboxEventConflict->value);
 * ```
 *
 * References: ADR-002, ADR-022, ADR-025; SPEC-001 §4.1.
 *
 * @api
 */
final class OutboxEventConflictException extends ConflictBase implements OrmException
{
    private function __construct()
    {
        parent::__construct(errorCode: OrmCode::OutboxEventConflict, message: 'Outbox event identity conflicts with the stored event.');
    }

    public static function identityMismatch(): self
    {
        return new self();
    }
}
