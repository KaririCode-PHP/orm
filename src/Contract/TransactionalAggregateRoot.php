<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

/**
 * Opt-in aggregate contract for transaction-aware domain event collection.
 *
 * Pending events remain available until acknowledged after the outermost
 * successful commit. Event identifiers must be stable and unique.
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
