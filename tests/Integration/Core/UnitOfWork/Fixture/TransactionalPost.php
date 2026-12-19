<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Contract\TransactionalAggregateRoot;

#[ORM\Entity(table: 'transactional_posts')]
final class TransactionalPost implements TransactionalAggregateRoot
{
    /** @var list<DomainEvent> */
    private array $events = [];

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public readonly int $id,
    ) {}

    public function record(string $type): DomainEvent
    {
        return $this->events[] = new PostEvent($type);
    }

    public function recordEvent(DomainEvent $event): void
    {
        $this->events[] = $event;
    }

    #[\Override]
    public function pendingDomainEvents(): array
    {
        return $this->events;
    }

    #[\Override]
    public function acknowledgeDomainEvents(array $eventIds): void
    {
        $this->events = array_values(array_filter(
            $this->events,
            static fn(DomainEvent $event): bool => !in_array($event->eventId, $eventIds, true),
        ));
    }

    #[\Override]
    public function drainDomainEvents(): array
    {
        throw new \LogicException('The ORM must not destructively read transaction-aware events.');
    }
}
