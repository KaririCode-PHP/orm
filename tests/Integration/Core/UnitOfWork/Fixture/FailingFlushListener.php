<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Contract\FlushListener;

/** Throws what it is given before the flush, after it, or never. */
final readonly class FailingFlushListener implements FlushListener
{
    public function __construct(
        private ?\Throwable $before = null,
        private ?\Throwable $after = null,
    ) {}

    #[\Override]
    public function preFlush(array $pendingChanges): void
    {
        if ($this->before !== null) {
            throw $this->before;
        }
    }

    #[\Override]
    public function postFlush(array $flushedChanges): void
    {
        if ($this->after !== null) {
            throw $this->after;
        }
    }
}
