<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\FlushListener;

/**
 * @phpstan-type Changes array{inserts: list<Entity>, updates: list<Entity>, deletes: list<Entity>, restores: list<Entity>, forceDeletes: list<Entity>}
 * @phpstan-type Flushed array{inserts: list<Entity>, updates: list<Entity>, deletes: list<Entity>, restores: list<Entity>, forceDeletes: list<Entity>, events: list<DomainEvent>}
 */
final class RecordingFlushListener implements FlushListener
{
    /** @var list<Changes> */
    public array $before = [];

    /** @var list<Flushed> */
    public array $after = [];

    #[\Override]
    public function preFlush(array $pendingChanges): void
    {
        $this->before[] = $pendingChanges;
    }

    #[\Override]
    public function postFlush(array $flushedChanges): void
    {
        $this->after[] = $flushedChanges;
    }
}
