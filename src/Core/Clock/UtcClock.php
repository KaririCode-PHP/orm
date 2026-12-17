<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Clock;

use Psr\Clock\ClockInterface;

// ── UtcClock ─────────────────────────────────────────────────────────

/**
 * The ORM's default PSR-20 clock: the current instant in UTC, the zone the
 * ORM stores datetimes in (ADR-018).
 *
 * Everything that reads the current instant takes a ClockInterface and
 * defaults to this one: TimestampableBehavior, AuditableBehavior, the
 * soft-delete stamp of UnitOfWork, MigrationGenerator's versions and the
 * TTLs of SecondLevelCache and ArrayQueryCache. A test or an application
 * passes its own clock to fix or shift the time.
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless.
 *
 * Side effects: reads the system clock.
 *
 * Example: `new TimestampableBehavior(clock: new UtcClock())`
 *
 * References: ADR-020; PSR-20.
 *
 * @api
 */
final class UtcClock implements ClockInterface
{
    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
