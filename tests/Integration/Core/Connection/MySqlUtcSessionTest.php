<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection;

use KaririCode\ORM\Core\Hydration\TypeConverter\DateTimeImmutableConverter;
use KaririCode\ORM\Core\Schema\Dialect\MySqlDialect;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── MySqlUtcSessionTest ──────────────────────────────────────────────

/**
 * The session runs in UTC (time_zone '+00:00'), and the dialect's DATETIME(6)
 * keeps the microseconds the converter writes.
 */
final class MySqlUtcSessionTest extends TestCase
{
    #[Test]
    public function aDatetimeKeepsTheInstantAndItsMicroseconds(): void
    {
        $connection = Databases::mysql($this);
        $dates      = new DateTimeImmutableConverter();
        $saoPaulo   = new \DateTimeImmutable('2026-12-06 10:00:00.250000', new \DateTimeZone('America/Sao_Paulo'));
        $column     = (new MySqlDialect())->mapType('datetime_immutable');

        self::assertSame(['tz' => '+00:00'], $connection->fetchOne('SELECT @@session.time_zone AS tz'));

        $connection->execute('DROP TABLE IF EXISTS utc_probe');
        $connection->execute("CREATE TABLE utc_probe (at {$column} NOT NULL)");
        $connection->execute('INSERT INTO utc_probe (at) VALUES (:at)', ['at' => $dates->toDb($saoPaulo)]);
        $read = $dates->toPHP($connection->fetchOne('SELECT at FROM utc_probe')['at'] ?? null);
        $connection->execute('DROP TABLE utc_probe');

        self::assertInstanceOf(\DateTimeImmutable::class, $read);
        self::assertSame('2026-12-06 13:00:00.250000', $read->format('Y-m-d H:i:s.u'));
        self::assertSame($saoPaulo->format('U.u'), $read->format('U.u'));
    }
}
