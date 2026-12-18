<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Event;

use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Event\DomainEventPublisher;
use KaririCode\ORM\Tests\Unit\Core\Outbox\ShippedEvent;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── DomainEventPublisherTest ─────────────────────────────────────────

final class DomainEventPublisherTest extends TestCase
{
    #[Test]
    public function publishAllDispatchesEachEventInOrder(): void
    {
        $seen      = [];
        $publisher = new DomainEventPublisher(static function (DomainEvent $event) use (&$seen): void {
            $seen[] = $event->eventId;
        });

        $publisher->publishAll([new ShippedEvent('e-1', new \DateTimeImmutable()), new ShippedEvent('e-2', new \DateTimeImmutable())]);
        $publisher->preFlush(['inserts' => [], 'updates' => [], 'deletes' => [], 'restores' => [], 'forceDeletes' => []]);

        self::assertSame(['e-1', 'e-2'], $seen, 'preFlush publishes nothing');
    }
}
