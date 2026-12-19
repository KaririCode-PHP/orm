<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

use KaririCode\Contract\SerializableData;

// ── DomainEvent ──────────────────────────────────────────────────────

/**
 * Something that happened to an aggregate, recorded for the transactional
 * outbox.
 *
 * OutboxWriter stores eventId, eventType and occurredAt in their columns
 * and the event's public properties, through json_encode(), as the payload:
 * state is public readonly properties and the event never serializes itself
 * (no jsonSerialize() or toArray()).
 *
 * Preconditions: eventId identifies one immutable event globally within an
 * outbox. Replay uses the same ID, type and JSON data. A different payload or
 * type using the same ID conflicts. Public properties are JSON-encodable.
 *
 * Thread-safety: immutable when declared readonly, as it should be.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     final readonly class OrderPlaced implements DomainEvent
 *     {
 *         public function __construct(
 *             public string $eventId, public string $eventType,
 *             public \DateTimeImmutable $occurredAt, public string $orderId,
 *         ) {}
 *     }
 *
 * References: ADR-002; Spec V4.3.3 §9.1, E-001.
 *
 * @since 4.7.0 (properties replace getEventId()/getEventType()/getOccurredAt()/jsonSerialize())
 *
 * @api
 */
interface DomainEvent extends SerializableData
{
    /** Unique id; the outbox de-duplicates on it. */
    public string $eventId { get; }

    /** Stable routing key, for example "order.placed". */
    public string $eventType { get; }

    public \DateTimeImmutable $occurredAt { get; }
}
