<?php

declare(strict_types=1);

namespace KaririCode\ORM\Event;

use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Contract\FlushListener;

// ── DomainEventPublisher ─────────────────────────────────────────────

/**
 * Hands the domain events of each flush to an application dispatcher once
 * they are committed, for in-process listeners (metrics, projections, cache
 * invalidation).
 *
 * Registered as a flush listener, postFlush() receives the events the flush
 * drained from its aggregates and wrote to the outbox, after the outermost
 * commit: a flush whose transaction, or an enclosing one, rolls back
 * publishes nothing. publishAll() dispatches a list itself, in order.
 *
 * Preconditions: the dispatcher does not write through the session that
 * flushed; durable delivery belongs to the outbox and its relay (ADR-002).
 * A dispatcher exception stops the remaining events of that flush and is
 * reported by FlushListenerException after the other listeners run.
 *
 * Thread-safety: stateless apart from the dispatcher it holds.
 *
 * Side effects: those of the dispatcher.
 *
 * Example: `$session->addFlushListener(new DomainEventPublisher(fn(DomainEvent $e) => $bus->dispatch($e)));`
 *
 * References: ADR-002, ADR-018; SPEC-001 §4.1; Laravel, Events
 * (dispatching after the outermost commit).
 *
 * @api
 */
final class DomainEventPublisher implements FlushListener
{
    /** @param \Closure(DomainEvent): void $dispatcher */
    public function __construct(
        private readonly \Closure $dispatcher,
    ) {}

    /** @param list<DomainEvent> $events */
    public function publishAll(array $events): void
    {
        foreach ($events as $event) {
            ($this->dispatcher)($event);
        }
    }

    #[\Override]
    public function preFlush(array $pendingChanges): void {}

    #[\Override]
    public function postFlush(array $flushedChanges): void
    {
        $this->publishAll($flushedChanges['events']);
    }
}
