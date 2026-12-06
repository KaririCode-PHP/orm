<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\UnitOfWork\Fixture;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\FlushListener;

/**
 * @phpstan-type Changes array{inserts: list<Entity>, updates: list<Entity>, deletes: list<Entity>, restores: list<Entity>, forceDeletes: list<Entity>}
 */
final class RecordingFlushListener implements FlushListener
{
    /** @var list<Changes> */
    public array $before = [];

    /** @var list<Changes> */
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
