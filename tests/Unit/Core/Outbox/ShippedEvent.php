<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Outbox;

use KaririCode\ORM\Contract\DomainEvent;

/** A domain event whose time the test chooses, zone included. */
final readonly class ShippedEvent implements DomainEvent
{
    public string $eventType;

    public function __construct(
        public string $eventId,
        public \DateTimeImmutable $occurredAt,
        public string $destination = 'São Paulo',
    ) {
        $this->eventType = 'order.shipped';
    }
}
