<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Clock;

use KaririCode\ORM\Core\Clock\UtcClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── UtcClockTest ─────────────────────────────────────────────────────

/** The default clock: the system instant, in UTC (ADR-020). */
final class UtcClockTest extends TestCase
{
    #[Test]
    public function itGivesTheCurrentInstantInUtc(): void
    {
        $before = time();
        $now    = (new UtcClock())->now();

        self::assertSame('UTC', $now->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $now->getTimestamp());
        self::assertLessThanOrEqual(time(), $now->getTimestamp());
    }
}
