<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

use KaririCode\Contract\SerializableData;

// ── DomainEvent ──────────────────────────────────────────────────────

/**
 * Something that happened to an aggregate, recorded for the transactional
 * outbox (ADR-002).
 *
 * Serialization follows Spec V4.3.3 §9.1 (E-001): state is exposed through
 * public readonly properties and json_encode() handles them; the event never
 * serializes itself (no jsonSerialize()/toArray()).
 *
 * Example:
 *   final readonly class OrderPlaced implements DomainEvent
 *   {
 *       public function __construct(
 *           public string $eventId,
 *           public string $eventType,
 *           public \DateTimeImmutable $occurredAt,
 *           public string $orderId,
 *       ) {}
 *   }
 *
 * @since 4.7.0 (properties replace getEventId()/getEventType()/getOccurredAt()/jsonSerialize())
 */
interface DomainEvent extends SerializableData
{
    /** Unique id; the outbox de-duplicates on it. */
    public string $eventId { get; }

    /** Stable routing key, for example "order.placed". */
    public string $eventType { get; }

    public \DateTimeImmutable $occurredAt { get; }
}
