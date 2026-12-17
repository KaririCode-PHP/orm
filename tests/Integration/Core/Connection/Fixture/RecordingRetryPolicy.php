<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection\Fixture;

use KaririCode\Contract\Resilience\RetryPolicy;

/** Retries a fixed number of times, and records each attempt it was asked about. */
final class RecordingRetryPolicy implements RetryPolicy
{
    /** @var list<int> */
    public array $attempts = [];

    public function __construct(
        private readonly int $retries,
        private readonly int $delayMilliseconds = 0,
    ) {}

    #[\Override]
    public function shouldRetry(\Throwable $error, int $attempt): bool
    {
        $this->attempts[] = $attempt;

        return $attempt <= $this->retries;
    }

    #[\Override]
    public function delayMilliseconds(\Throwable $error, int $attempt): int
    {
        return $this->delayMilliseconds;
    }
}
