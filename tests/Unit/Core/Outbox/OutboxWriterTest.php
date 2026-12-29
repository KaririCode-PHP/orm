<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Outbox;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Core\Schema\Dialect\SqliteDialect;
use KaririCode\ORM\Exception\InvalidIdentifierException;
use KaririCode\ORM\Exception\OutboxEventConflictException;
use KaririCode\ORM\Exception\NoActiveTransactionException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── OutboxWriterTest ─────────────────────────────────────────────────

/** The INSERT the outbox writes: UTC times and the ignore clause of the connection's database. */
final class OutboxWriterTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>}> */
    private array $statements = [];

    #[Test]
    public function occurredAtIsWrittenAsUtc(): void
    {
        $event = new ShippedEvent('e-1', new \DateTimeImmutable('2026-12-06 10:00:00.250000', new \DateTimeZone('America/Fortaleza')));

        (new OutboxWriter())->writeAll($this->connection('pgsql'), [$event]);

        self::assertSame('2026-12-06 13:00:00.250000', $this->statements[0][1]['occurred_at_0'] ?? null);
        self::assertSame('e-1', $this->statements[0][1]['event_id_0'] ?? null);
        $payload = $this->statements[0][1]['payload_0'] ?? null;
        self::assertIsString($payload);
        self::assertStringContainsString('"destination":"São Paulo"', $payload, 'unescaped UTF-8 JSON');
    }

    #[Test]
    public function withoutADialectTheDriverPicksTheIgnoreClause(): void
    {
        $event = new ShippedEvent('e-2', new \DateTimeImmutable('2026-12-06 10:00:00'));

        (new OutboxWriter(schema: 'billing'))->writeAll($this->connection('mysql'), [$event]);

        self::assertSame(
            'INSERT INTO billing.orm_outbox (event_id, event_type, payload, occurred_at) VALUES (:event_id_0, :event_type_0, :payload_0, :occurred_at_0) ON DUPLICATE KEY UPDATE event_id = event_id',
            $this->statements[0][0],
        );
    }

    #[Test]
    public function aGivenDialectWins(): void
    {
        (new OutboxWriter(dialect: new SqliteDialect()))->writeAll($this->connection('mysql'), [new ShippedEvent('e-3', new \DateTimeImmutable())]);

        self::assertStringEndsWith(' ON CONFLICT (event_id) DO NOTHING', $this->statements[0][0]);
    }

    #[Test]
    public function noEventsWriteNothing(): void
    {
        (new OutboxWriter())->writeAll($this->connection('pgsql'), []);

        self::assertSame([], $this->statements);
    }

    #[Test]
    public function mysqlStillChecksTheDurableRowWhenFoundRowsReportsOne(): void
    {
        $connection = self::createMock(DatabaseConnection::class);
        $connection->method('driverName')->willReturn('mysql');
        $connection->method('inTransaction')->willReturn(true);
        $connection->expects(self::once())->method('execute')->willReturn(1);
        $connection->expects(self::once())->method('fetchAll')
            ->with('SELECT event_id, event_type, payload FROM orm_outbox WHERE event_id IN (:event_id_0) FOR UPDATE', ['event_id_0' => 'e-4'])
            ->willReturn([['event_id' => 'e-4', 'event_type' => 'different', 'payload' => '{}']]);

        $this->expectException(OutboxEventConflictException::class);
        (new OutboxWriter())->writeAll($connection, [new ShippedEvent('e-4', new \DateTimeImmutable())]);
    }

    #[Test]
    public function aNonEmptyWriteCannotStartInAutocommit(): void
    {
        $connection = self::createMock(DatabaseConnection::class);
        $connection->method('inTransaction')->willReturn(false);
        $connection->expects(self::never())->method('execute');
        $this->expectException(NoActiveTransactionException::class);

        (new OutboxWriter())->writeAll($connection, [new ShippedEvent('e-5', new \DateTimeImmutable())]);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aSchemaThatIsNoNameWritesNothing(): void
    {
        $connection = self::createMock(DatabaseConnection::class);
        $connection->method('driverName')->willReturn('pgsql');
        $connection->method('inTransaction')->willReturn(true);
        $connection->expects(self::never())->method('execute');
        $this->expectException(InvalidIdentifierException::class);

        (new OutboxWriter(schema: 'public; DROP TABLE users'))->writeAll($connection, [new ShippedEvent('e-6', new \DateTimeImmutable())]);
    }

    private function connection(string $driver): DatabaseConnection
    {
        $connection = self::createStub(DatabaseConnection::class);
        $connection->method('driverName')->willReturn($driver);
        $connection->method('inTransaction')->willReturn(true);
        $connection->method('fetchAll')->willReturnCallback(function (): array {
            $params = $this->statements[0][1];
            return [['event_id' => $params['event_id_0'], 'event_type' => $params['event_type_0'], 'payload' => $params['payload_0']]];
        });
        $connection->method('execute')->willReturnCallback(function (string $sql, array $bindings = []): int {
            /** @var array<string, mixed> $bindings */
            $this->statements[] = [$sql, $bindings];

            return 1;
        });

        return $connection;
    }
}
