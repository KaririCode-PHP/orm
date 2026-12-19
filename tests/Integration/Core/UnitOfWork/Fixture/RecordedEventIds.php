<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Contract\DomainEvent;

final class RecordedEventIds
{
    /** @var list<string> */
    private array $ids = [];

    public function record(DomainEvent $event): void
    {
        $this->ids[] = $event->eventId;
    }

    /** @return list<string> */
    public function all(): array
    {
        return $this->ids;
    }
}
