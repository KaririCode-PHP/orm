<?php

declare(strict_types=1);

namespace KaririCode\ORM\Event;

use KaririCode\ORM\Contract\DomainEvent;

// ── DomainEventPublisher ─────────────────────────────────────────────

/**
 * Collects domain events drained from AggregateRoots after flush and
 * dispatches them via a configurable dispatcher callable.
 *
 * The key invariant (ADR-ORM-015): events are dispatched AFTER the transaction
 * commits, never before. This prevents phantom events if the commit rolls back.
 *
 * Two dispatch strategies (both configurable via the $dispatcher parameter):
 *
 *   1. In-process dispatch (default):
 *      fn(DomainEvent $event) => $bus->dispatch($event)
 *      Events are dispatched synchronously after each flush.
 *
 *   2. Outbox-only (via OutboxWriter, already wired in UnitOfWork):
 *      The OutboxWriter already persists events inside the transaction.
 *      DomainEventPublisher is then not needed — use it only for additional
 *      in-process listeners (metrics, cache invalidation, projections).
 *
 * Integration with the application event bus:
 *
 *   // Using Symfony Messenger:
 *   $publisher = new DomainEventPublisher(
 *       fn(DomainEvent $e) => $messageBus->dispatch($e)
 *   );
 *
 *   // Using PSR-14 EventDispatcherInterface:
 *   $publisher = new DomainEventPublisher(
 *       fn(DomainEvent $e) => $dispatcher->dispatch($e)
 *   );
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
