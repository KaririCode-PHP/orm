<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Contract\DomainEvent;

final readonly class PostEvent implements DomainEvent
{
    public string $eventId;

    public \DateTimeImmutable $occurredAt;

    public function __construct(public string $eventType)
    {
        $this->eventId    = bin2hex(random_bytes(8));
        $this->occurredAt = new \DateTimeImmutable('2026-12-06 10:00:00');
    }
}
