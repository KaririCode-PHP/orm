<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

/**
 * Opt-in aggregate contract for transaction-aware domain event collection.
 *
 * Pending events remain available until acknowledged after the outermost
 * successful commit. Event identifiers must be stable and unique.
 *
 * Across repeated flushes, a connection supporting KeyedCommitCallbacks
 * stages each event once per transaction. Other connections retain durable
 * outbox deduplication but may report the same event to flush listeners.
 *
 * Preconditions: event identifiers are stable and unique for the outbox.
 * Thread-safety: an aggregate belongs to one unit of work at a time.
 * Side effects: acknowledgement removes only the selected pending events.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\DomainEvent;
 * use KaririCode\ORM\Contract\TransactionalAggregateRoot;
 *
 * final class Order implements TransactionalAggregateRoot
 * {
 *     public array $pending = [];
 *
 *     public function pendingDomainEvents(): array
 *     {
 *         return array_values($this->pending);
 *     }
 *
 *     public function acknowledgeDomainEvents(array $eventIds): void
 *     {
 *         $this->pending = array_diff_key($this->pending, array_flip($eventIds));
 *     }
 *
 *     public function drainDomainEvents(): array
 *     {
 *         [$events, $this->pending] = [$this->pendingDomainEvents(), []];
 *         return $events;
 *     }
 * }
 *
 * $order = new Order();
 * $order->pending['evt-1'] = new class implements DomainEvent {
 *     public string $eventId = 'evt-1';
 *     public string $eventType = 'order.paid';
 *     public DateTimeImmutable $occurredAt {
 *         get => new DateTimeImmutable('2026-12-06');
 *     }
 * };
 * assert(count($order->pendingDomainEvents()) === 1);   // still pending: nothing has committed
 *
 * $order->acknowledgeDomainEvents(['evt-1']);
 * assert($order->pendingDomainEvents() === []);
 * ```
 *
 * References: SPEC-001 §4.1; ADR-002.
 *
 * @api
 */
interface TransactionalAggregateRoot extends AggregateRoot
{
    /**
     * Returns pending events in recording order without removing them.
     *
     * @return list<DomainEvent>
     */
    public function pendingDomainEvents(): array;

    /**
     * Removes only the specified events. Unknown identifiers are ignored.
     * Implementations must not throw or perform external I/O.
     *
     * @param list<string> $eventIds
     */
    public function acknowledgeDomainEvents(array $eventIds): void;
}
