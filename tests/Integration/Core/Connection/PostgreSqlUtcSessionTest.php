<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection;

use KaririCode\ORM\Core\Hydration\TypeConverter\DateTimeImmutableConverter;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── PostgreSqlUtcSessionTest ─────────────────────────────────────────

/**
 * The session runs in UTC, so a timestamptz written as UTC wall-clock time
 * keeps its instant whatever the server's TimeZone (PostgreSQL 16 §8.5.1.3).
 */
final class PostgreSqlUtcSessionTest extends TestCase
{
    #[Test]
    public function aTimestamptzKeepsTheInstantWrittenFromAnotherZone(): void
    {
        $connection = Databases::pgsql($this);
        $dates      = new DateTimeImmutableConverter();
        $saoPaulo   = new \DateTimeImmutable('2026-12-06 10:00:00.250000', new \DateTimeZone('America/Sao_Paulo'));

        self::assertSame(['tz' => 'UTC'], $connection->fetchOne("SELECT current_setting('TimeZone') AS tz"));

        $connection->execute('CREATE TEMPORARY TABLE utc_probe (at TIMESTAMPTZ NOT NULL)');
        $connection->execute('INSERT INTO utc_probe (at) VALUES (:at)', ['at' => $dates->toDb($saoPaulo)]);
        $row = $connection->fetchOne("SELECT at, to_char(at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') AS utc FROM utc_probe");

        self::assertSame('2026-12-06 13:00:00.250000', $row['utc'] ?? null);
        $read = $dates->toPHP($row['at'] ?? null);
        self::assertInstanceOf(\DateTimeImmutable::class, $read);
        self::assertSame($saoPaulo->format('U.u'), $read->format('U.u'));
    }
}
