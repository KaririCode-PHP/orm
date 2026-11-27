<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── AggregateRoot ────────────────────────────────────────────────────

/**
 * Contract for DDD aggregate roots that produce domain events.
 *
 * Domain events collected here are drained by the UnitOfWork immediately
 * after flush() and written atomically to the outbox table within the
 * same transaction (ADR-ORM-002 §4 — Outbox Pattern).
 *
 * Implementing entities must manage the event list internally:
 *
 *   private array $domainEvents = [];
 *
 *   protected function recordEvent(DomainEvent $event): void {
 *       $this->domainEvents[] = $event;
 *   }
 *
 * The ORM drains events via drainDomainEvents() — not via direct property
 * access — to preserve encapsulation across the aggregate boundary.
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
