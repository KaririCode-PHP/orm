<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── AggregateRoot ────────────────────────────────────────────────────

/**
 * An entity that records domain events for the transactional outbox.
 *
 * During flush, right after an aggregate's INSERT, UPDATE or DELETE,
 * UnitOfWork calls drainDomainEvents() and OutboxWriter writes the events
 * in the same transaction, so they commit or roll back with the change. An
 * aggregate the flush does not write keeps its events.
 *
 * Preconditions: drainDomainEvents() returns the recorded events in order
 * and forgets them, so a second call returns [].
 *
 * Thread-safety: the event list is per-instance state of the aggregate.
 *
 * Side effects: the implementation empties its event list.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\AggregateRoot;
 * use KaririCode\ORM\Contract\DomainEvent;
 *
 * final class Order implements AggregateRoot
 * {
 *     private array $events = [];
 *
 *     public function pay(): void
 *     {
 *         $this->events[] = new class implements DomainEvent {
 *             public string $eventId = 'evt-1';
 *             public string $eventType = 'order.paid';
 *             public DateTimeImmutable $occurredAt {
 *                 get => new DateTimeImmutable('2026-12-06 10:00 UTC');
 *             }
 *         };
 *     }
 *
 *     public function drainDomainEvents(): array
 *     {
 *         [$events, $this->events] = [$this->events, []];
 *         return $events;
 *     }
 * }
 *
 * $order = new Order();
 * $order->pay();
 *
 * assert($order->drainDomainEvents()[0]->eventType === 'order.paid');
 * assert($order->drainDomainEvents() === []);
 * ```
 *
 * References: ADR-002; SPEC-001 §4.1.
 *
 * @api
 */
interface AggregateRoot extends Entity
{
    /**
     * Returns all pending domain events and clears the internal list.
     *
     * Called exactly once per flush cycle by the UnitOfWork. After this
     * call the entity's event list MUST be empty.
     *
     * @return list<DomainEvent>
     */
    public function drainDomainEvents(): array;
}
