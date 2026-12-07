<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Support;

use Psr\Clock\ClockInterface;

// ── FrozenClock ──────────────────────────────────────────────────────

/** A PSR-20 clock that stays at one instant until a test advances it. */
final class FrozenClock implements ClockInterface
{
    private \DateTimeImmutable $now;

    public function __construct(string $time = '2026-12-06 12:00:00.000000', string $zone = 'UTC')
    {
        $this->now = new \DateTimeImmutable($time, new \DateTimeZone($zone));
    }

    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->add(new \DateInterval("PT{$seconds}S"));
    }
}
