<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Outbox;

use KaririCode\ORM\Contract\DomainEvent;

final readonly class CollisionEvent implements DomainEvent
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public string $eventId,
        public array $details,
        public string $eventType = 'order.paid',
        public \DateTimeImmutable $occurredAt = new \DateTimeImmutable('2026-12-19T11:00:00Z'),
    ) {}
}
