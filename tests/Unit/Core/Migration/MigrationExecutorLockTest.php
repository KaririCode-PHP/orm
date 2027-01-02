<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Migration;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\MigrationException;
use KaririCode\ORM\Exception\MigrationVersionTakenException;
use KaririCode\ORM\Core\Migration\Migration;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Core\Migration\MigrationRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── MigrationExecutorLockTest ────────────────────────────────────────

/**
 * The statements that take and release the migration lock on each driver,
 * recorded by a stub connection; PostgreSqlMigrationLockTest and
 * MySqlMigrationLockTest run them against the real servers.
 */
final class MigrationExecutorLockTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>}> */
    private array $lockCalls = [];

    #[Test]
    public function postgreSqlHoldsTheAdvisoryLockForTheRun(): void
    {
        self::assertSame([], $this->executor('pgsql', [['acquired' => true]])->migrate([]));

        self::assertSame([
            ['SELECT pg_try_advisory_lock(:key) AS acquired', ['key' => MigrationExecutor::LOCK_KEY]],
            ['SELECT pg_advisory_unlock(:key) AS released', ['key' => MigrationExecutor::LOCK_KEY]],
        ], $this->lockCalls);
    }

    #[Test]
    public function postgreSqlPollsUntilTheOtherSessionLetsGo(): void
    {
        $this->executor('pgsql', [['acquired' => false], ['acquired' => true]], timeout: 60)->migrate([]);

        self::assertSame(
            ['SELECT pg_try_advisory_lock(:key) AS acquired', 'SELECT pg_try_advisory_lock(:key) AS acquired', 'SELECT pg_advisory_unlock(:key) AS released'],
            array_column($this->lockCalls, 0),
        );
    }

    #[Test]
    public function postgreSqlWaitsBetweenAttemptsUntilTheTimeout(): void
    {
        $start = microtime(true);

        try {
            $this->executor('pgsql', [['acquired' => false]], timeout: 1)->migrate([]);
            self::fail('the run went ahead without the lock');
        } catch (MigrationException) {
        }

        // At most ten attempts, 100 ms apart: a slow machine makes fewer, a loop that never sleeps thousands
        self::assertGreaterThanOrEqual(1.0, microtime(true) - $start);
        self::assertLessThanOrEqual(20, count($this->lockCalls));
    }

    #[Test]
    public function postgreSqlTreatsNoAnswerAsNotAcquired(): void
    {
        $this->expectExceptionCode(5291);

        $this->executor('pgsql', [null], timeout: 0)->migrate([]);
    }

    #[Test]
    public function theDefaultWaitIsSixtySeconds(): void
    {
        $connection = self::createStub(DatabaseConnection::class);
        $connection->method('driverName')->willReturn('mysql');
        $connection->method('fetchAll')->willReturn([]);
        $connection->method('fetchOne')->willReturnCallback(function (string $sql, array $bindings = []): array {
            /** @var array<string, mixed> $bindings */
            $this->lockCalls[] = [$sql, $bindings];

            return ['acquired' => 1];
        });

        (new MigrationExecutor($connection, new MigrationRepository($connection)))->migrate([]);

        self::assertSame(60, $this->lockCalls[0][1]['timeout'] ?? null);
    }

    #[Test]
    public function postgreSqlGivesUpAfterTheTimeoutWithoutRunning(): void
    {
        $executor = $this->executor('pgsql', [['acquired' => false]], timeout: 0);

        try {
            $executor->migrate([$this->failingMigration()]);
            self::fail('the run went ahead without the lock');
        } catch (MigrationException $e) {
            self::assertSame(5291, $e->getCode());
            self::assertStringContainsString((string) MigrationExecutor::LOCK_KEY, $e->getMessage());
        }
        self::assertSame(['SELECT pg_try_advisory_lock(:key) AS acquired'], array_column($this->lockCalls, 0));
    }

    #[Test]
    public function mySqlHoldsTheNamedLockForTheRun(): void
    {
        self::assertNull($this->executor('mysql', [['acquired' => '1']], timeout: 7)->rollback([]));

        self::assertSame([
            ['SELECT GET_LOCK(:name, :timeout) AS acquired', ['name' => MigrationExecutor::LOCK_NAME, 'timeout' => 7]],
            ['SELECT RELEASE_LOCK(:name) AS released', ['name' => MigrationExecutor::LOCK_NAME]],
        ], $this->lockCalls);
    }

    /** @return iterable<string, array{array<string, mixed>|null}> GET_LOCK() gives 0 on timeout and NULL on error */
    public static function refusedMySqlLocks(): iterable
    {
        yield 'timed out' => [['acquired' => 0]];
        yield 'error' => [['acquired' => null]];
        yield 'no row' => [null];
    }

    /** @param array<string, mixed>|null $answer */
    #[DataProvider('refusedMySqlLocks')]
    #[Test]
    public function mySqlRefusesToRunWithoutTheLock(?array $answer): void
    {
        try {
            $this->executor('mysql', [$answer])->migrate([$this->failingMigration()]);
            self::fail('the run went ahead without the lock');
        } catch (MigrationException $e) {
            self::assertSame(5291, $e->getCode());
            self::assertStringContainsString(MigrationExecutor::LOCK_NAME, $e->getMessage());
        }
        self::assertCount(1, $this->lockCalls);
    }

    #[Test]
    public function aFailedMigrationStillReleasesTheLock(): void
    {
        try {
            $this->executor('pgsql', [['acquired' => true]])->migrate([$this->failingMigration()]);
            self::fail('the failing migration was applied');
        } catch (MigrationException $e) {
            self::assertSame(5293, $e->getCode());
        }

        self::assertSame('SELECT pg_advisory_unlock(:key) AS released', $this->lockCalls[1][0] ?? null);
    }

    #[Group('fail-closed')]
    #[Test]
    public function twoMigrationsOfOneVersionAreRefusedWithoutWaitingForTheLock(): void
    {
        $executor = $this->executor('pgsql', [['acquired' => false]], timeout: 60);

        foreach ([$executor->migrate(...), $executor->rollback(...)] as $run) {
            try {
                $run([$this->failingMigration(), $this->failingMigration()]);
                self::fail('the run went ahead with two migrations of one version');
            } catch (MigrationVersionTakenException $refused) {
                self::assertSame('20261206_000000_000000', $refused->version);
            }
        }
        self::assertSame([], $this->lockCalls);
    }

    #[Test]
    public function sqliteTakesNoLock(): void
    {
        $this->executor('sqlite', [])->migrate([]);

        self::assertSame([], $this->lockCalls);
    }

    /** @param list<array<string, mixed>|null> $answers what the lock statements return, in order; the last one repeats */
    private function executor(string $driver, array $answers, int $timeout = 1): MigrationExecutor
    {
        $connection = self::createStub(DatabaseConnection::class);
        $connection->method('driverName')->willReturn($driver);
        $connection->method('fetchAll')->willReturn([]);
        $connection->method('fetchOne')->willReturnCallback(function (string $sql, array $bindings = []) use (&$answers): ?array {
            /** @var array<string, mixed> $bindings */
            $this->lockCalls[] = [$sql, $bindings];

            return count($answers) > 1 ? array_shift($answers) : ($answers[0] ?? null);
        });

        return new MigrationExecutor(connection: $connection, repository: new MigrationRepository($connection), lockTimeoutSeconds: $timeout);
    }

    private function failingMigration(): Migration
    {
        return new class implements Migration {
            public function version(): string
            {
                return '20261206_000000_000000';
            }

            public function description(): string
            {
                return 'fails';
            }

            public function up(DatabaseConnection $connection): void
            {
                throw new \RuntimeException('up failed');
            }

            public function down(DatabaseConnection $connection): void {}
        };
    }
}
