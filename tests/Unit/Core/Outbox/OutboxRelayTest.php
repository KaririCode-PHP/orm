<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Outbox;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Outbox\OutboxRelay;
use KaririCode\ORM\Exception\InvalidRelayAttemptsException;
use KaririCode\ORM\Exception\OutboxRowChangedException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Exception\UnsupportedLockException;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── OutboxRelayTest ──────────────────────────────────────────────────

/** When a relay takes no event, and when it does not commit the one it took (ADR-024). */
#[Group('fail-closed')]
final class OutboxRelayTest extends TestCase
{
    /** @var list<string> */
    private array $published = [];

    #[Test]
    #[TestWith([0])]
    #[TestWith([101])]
    public function theNumberOfAttemptsHasALimit(int $attempts): void
    {
        $this->expectException(InvalidRelayAttemptsException::class);

        new OutboxRelay(self::createStub(DatabaseConnection::class), maxAttempts: $attempts);
    }

    #[Test]
    public function withoutRowLocksNoEventIsTaken(): void
    {
        $this->expectException(UnsupportedLockException::class);

        (new OutboxRelay(Databases::sqlite()))->poll($this->publish(...));
    }

    #[Test]
    public function insideATransactionOfTheCallerNoEventIsTaken(): void
    {
        $connection = $this->connection(updated: 1);
        $connection->method('inTransaction')->willReturn(true);
        $connection->expects(self::never())->method('fetchOne');

        try {
            (new OutboxRelay($connection))->poll($this->publish(...));
            self::fail('The delivery would depend on the transaction of the caller.');
        } catch (UnsupportedLockException) {
            self::assertSame([], $this->published);
        }
    }

    #[Test]
    public function anEventWhoseStateIsNotStoredStaysPending(): void
    {
        $connection = $this->connection(updated: 0);
        $connection->method('inTransaction')->willReturnOnConsecutiveCalls(false, true);
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())->method('rollBack');

        try {
            (new OutboxRelay($connection))->poll($this->publish(...));
            self::fail('The event was acknowledged.');
        } catch (OutboxRowChangedException) {
            self::assertSame(['e-1'], $this->published);
        }
    }

    #[Test]
    public function aDatabaseThatFailsKeepsTheEvents(): void
    {
        $failure    = QueryException::executionFailed('SELECT', '42P01');
        $connection = self::createMock(DatabaseConnection::class);
        $connection->method('driverName')->willReturn('pgsql');
        $connection->method('inTransaction')->willReturnOnConsecutiveCalls(false, true);
        $connection->method('fetchOne')->willThrowException($failure);
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())->method('rollBack');

        try {
            (new OutboxRelay($connection))->poll($this->publish(...));
            self::fail('The failure was swallowed.');
        } catch (QueryException $surfaced) {
            self::assertSame($failure, $surfaced);
            self::assertSame([], $this->published);
        }
    }

    private function publish(string $eventId, string $eventType, string $payload): void
    {
        $this->published[] = $eventId;
    }

    private function connection(int $updated): DatabaseConnection&\PHPUnit\Framework\MockObject\MockObject
    {
        $connection = self::createMock(DatabaseConnection::class);
        $connection->method('driverName')->willReturn('pgsql');
        $connection->method('fetchOne')->willReturn(['event_id' => 'e-1', 'event_type' => 'order.paid', 'payload' => '{}', 'attempts' => 0]);
        $connection->method('execute')->willReturn($updated);

        return $connection;
    }
}
