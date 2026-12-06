<?php

declare(strict_types=1);

namespace KaririCode\ORM\Event;

use KaririCode\ORM\Contract\DomainEvent;

// ── DomainEventPublisher ─────────────────────────────────────────────

/**
 * Hands domain events to an application dispatcher after a flush returns,
 * for in-process listeners (metrics, projections, cache invalidation).
 *
 * publishAll() calls the dispatcher once per event, in order;
 * flushAndPublish() runs the flush, then publishes what the drainer
 * returns, so a rolled-back flush publishes nothing. The flush itself drains
 * every aggregate it writes into the outbox: a drainer that asks those
 * aggregates afterwards gets nothing. Collect events the outbox does not
 * carry, or read the outbox in a relay.
 *
 * Preconditions: call it outside a transaction; a dispatcher exception stops
 * the remaining events.
 *
 * Thread-safety: stateless apart from the dispatcher it holds.
 *
 * Side effects: those of the dispatcher.
 *
 * Example:
 *
 *     $publisher = new DomainEventPublisher(fn(DomainEvent $e) => $bus->dispatch($e));
 *     $publisher->flushAndPublish(
 *         flush: $session->flush(...),
 *         eventDrainer: $collector->drain(...),
 *     );
 *
 * References: ADR-002; SPEC-001 §4.1; QD-V433-COMPLIANCE (findings).
 */
final class DomainEventPublisher
{
    /** @param \Closure(DomainEvent): void $dispatcher */
    public function __construct(
        private readonly \Closure $dispatcher,
    ) {}

    /**
     * Dispatches all collected domain events.
     *
     * Call this after Session::flush() — never inside a transaction.
     *
     * @param list<DomainEvent> $events
     */
    public function publishAll(array $events): void
    {
        foreach ($events as $event) {
            ($this->dispatcher)($event);
        }
    }

    /**
     * Wraps a flush() call and auto-publishes drained events afterward.
     *
     * Usage:
     *
     *   $publisher->flushAndPublish(
     *       flush:        fn() => $entityManager->flush(),
     *       eventDrainer: fn() => $aggregateRoot->drainDomainEvents(),
     *   );
     *
     * @param callable(): void                          $flush
     * @param callable(): list<DomainEvent>    $eventDrainer
     */
    public function flushAndPublish(callable $flush, callable $eventDrainer): void
    {
        $flush();
        $this->publishAll($eventDrainer());
    }
}
