<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Exception\ConnectionException;
use KaririCode\ORM\Exception\ConnectionQuarantinedException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Exception\ReconnectInsideTransactionException;
use KaririCode\ORM\Exception\RlsActivationFailedException;
use KaririCode\ORM\Exception\TransactionException;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Tests\Integration\Core\Connection\Fixture\RecordingRetryPolicy;
use KaririCode\ORM\Tests\Integration\Core\Connection\Fixture\RecordingTenantStrategy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── SqliteConnectionTest ─────────────────────────────────────────────

/** Statements, bindings, transactions and retries of Connection, on SQLite in memory. */
final class SqliteConnectionTest extends TestCase
{
    #[Test]
    public function everyStatementIsLoggedWithItsDurationInMilliseconds(): void
    {
        $log        = new InMemoryQueryLogger();
        $connection = $this->connect(logger: $log);

        $connection->execute('CREATE TABLE t (n INTEGER)');
        $connection->fetchAll('SELECT n FROM t');
        $connection->fetchOne('SELECT n FROM t WHERE n = :n', ['n' => 1]);
        iterator_to_array($connection->fetchGenerator('SELECT 1 AS n'));

        self::assertSame(
            [
                ['CREATE TABLE t (n INTEGER)', []],
                ['SELECT n FROM t', []],
                ['SELECT n FROM t WHERE n = :n', ['n' => 1]],
                ['SELECT 1 AS n', []],
            ],
            array_map(static fn(array $query): array => [$query['sql'], $query['bindings']], $log->all()),
        );
        foreach ($log->all() as $query) {
            self::assertGreaterThanOrEqual(0.0, $query['durationMs']);
            self::assertLessThan(5_000.0, $query['durationMs'], $query['sql']);
        }
    }

    /** It was told by its exception alone, so a log of the statements did not have the one that failed. */
    #[Test]
    public function soIsOneThatFails(): void
    {
        $log        = new InMemoryQueryLogger();
        $connection = $this->connect(logger: $log);
        $statements = [
            static fn(): int => $connection->execute('INSERT INTO missing VALUES (:n)', ['n' => 1]),
            static fn(): array => $connection->fetchAll('SELECT n FROM missing'),
            static fn(): ?array => $connection->fetchOne('SELECT n FROM missing WHERE n = ?', [2]),
            static fn(): array => iterator_to_array($connection->fetchGenerator('SELECT 1 FROM missing')),
        ];
        foreach ($statements as $statement) {
            try {
                $statement();
                self::fail('the statement succeeded');
            } catch (QueryException) {
            }
        }

        self::assertSame(
            [
                ['INSERT INTO missing VALUES (:n)', ['n' => 1]],
                ['SELECT n FROM missing', []],
                ['SELECT n FROM missing WHERE n = ?', [2]],
                ['SELECT 1 FROM missing', []],
            ],
            array_map(static fn(array $query): array => [$query['sql'], $query['bindings']], $log->all()),
        );
    }

    /** One that is retried is one statement to the caller, whatever it takes. */
    #[Test]
    public function aStatementThatIsRetriedIsLoggedOnce(): void
    {
        $log        = new InMemoryQueryLogger();
        $connection = $this->connect(logger: $log, retryPolicy: new RecordingRetryPolicy(retries: 2));
        try {
            $connection->execute('INSERT INTO missing VALUES (1)');
            self::fail('the statement succeeded');
        } catch (QueryException) {
        }

        self::assertCount(1, $log->all());
    }

    /** SQLite gives up the transaction at the first failure here, so that the second statement is not sent. */
    #[Test]
    public function whatAnAbortedTransactionRefusesIsNotLogged(): void
    {
        $log        = new InMemoryQueryLogger();
        $connection = $this->connect(logger: $log);
        $connection->execute('CREATE TABLE t (n INTEGER NOT NULL)');
        $connection->beginTransaction();
        foreach (['INSERT OR ROLLBACK INTO t VALUES (NULL)', 'INSERT INTO t VALUES (1)'] as $sql) {
            try {
                $connection->execute($sql);
                self::fail('the statement succeeded');
            } catch (QueryException) {
            }
        }
        $connection->rollBack();

        self::assertSame(['CREATE TABLE t (n INTEGER NOT NULL)', 'INSERT OR ROLLBACK INTO t VALUES (NULL)'], array_column($log->all(), 'sql'));
    }

    #[Test]
    public function aGeneratorYieldsEachRowAndLogsEvenWhenLeftEarly(): void
    {
        $log        = new InMemoryQueryLogger();
        $connection = $this->connect(logger: $log);

        self::assertSame(
            [['n' => 1], ['n' => 2]],
            iterator_to_array($connection->fetchGenerator('SELECT 1 AS n UNION ALL SELECT 2'), false),
        );

        $rows = $connection->fetchGenerator('SELECT 3 AS n UNION ALL SELECT 4');
        self::assertSame(['n' => 3], $rows->current());
        unset($rows);

        self::assertCount(2, $log->all(), 'the generator left after its first row still logs its statement');
    }

    #[Test]
    public function reconnectingOpensAFreshConnection(): void
    {
        $connection = $this->connect();
        $connection->execute('CREATE TABLE t (n INTEGER)');

        $connection->reconnect();

        self::assertSame([], $connection->fetchAll("SELECT name FROM sqlite_master WHERE name = 't'"), 'a new in-memory database');
    }

    #[Test]
    public function positionalBindingsAreNumberedFromOne(): void
    {
        self::assertSame(['a' => 10, 'b' => 20], $this->connect()->fetchOne('SELECT ? AS a, ? AS b', [10, 20]));
    }

    #[Test]
    public function valuesAreBoundAndFetchedWithTheirNativeTypes(): void
    {
        $row = $this->connect()->fetchOne(
            'SELECT typeof(:i) AS i, typeof(:b) AS b, typeof(:s) AS s, typeof(:z) AS z, :i AS int_value, 1.5 AS float_value',
            ['i' => 7, 'b' => true, 's' => 'x', 'z' => null],
        );

        self::assertSame(
            ['i' => 'integer', 'b' => 'integer', 's' => 'text', 'z' => 'null', 'int_value' => 7, 'float_value' => 1.5],
            $row,
        );
    }

    #[Test]
    public function aNumericColumnAliasComesBackAsAnIntegerKey(): void
    {
        $connection = $this->connect();

        self::assertSame([0 => 5], $connection->fetchOne('SELECT 5 AS "0"'));
        self::assertSame([[0 => 5]], $connection->fetchAll('SELECT 5 AS "0"'));
    }

    #[Test]
    public function whatEndsOrFollowsATransactionNeedsAnOpenOne(): void
    {
        $connection = $this->connect();

        $calls = [
            'commit'               => $connection->commit(...),
            'rollBack'             => $connection->rollBack(...),
            'afterCommitOnce'      => static fn(): bool => $connection->afterCommitOnce('key', static function (): void {}),
            'onTransactionDiscard' => static fn() => $connection->onTransactionDiscard('key', static function (): void {}),
        ];
        foreach ($calls as $name => $call) {
            try {
                $call();
                self::fail("{$name}() ran without a transaction");
            } catch (TransactionException $e) {
                self::assertSame(5233, $e->getCode(), $name);
            }
        }
    }

    #[Test]
    public function anOpenTransactionIsNotLostToAReconnection(): void
    {
        $connection = $this->connect();
        $connection->execute('CREATE TABLE t (n INTEGER)');
        $connection->beginTransaction();
        $connection->execute('INSERT INTO t (n) VALUES (1)');

        try {
            $connection->reconnect();
            self::fail('The transaction was discarded.');
        } catch (ReconnectInsideTransactionException) {
            $connection->commit();
        }
        self::assertSame([['n' => 1]], $connection->fetchAll('SELECT n FROM t'));
    }

    #[Test]
    public function aConnectionWhoseLocksAreNotReleasedIsNotUsedAgain(): void
    {
        $strategy   = new RecordingTenantStrategy(requiresTransaction: true);
        $connection = $this->connect(strategy: $strategy);
        $strategy->releaseFailure = new \RuntimeException('The locks are still held.');
        $connection->beginTransaction();

        try {
            $connection->commit();
            self::fail('The failure was swallowed.');
        } catch (\RuntimeException $failure) {
            self::assertSame($strategy->releaseFailure, $failure);
        }
        $this->expectException(ConnectionQuarantinedException::class);
        $connection->fetchOne('SELECT 1');
    }

    #[Test]
    #[Group('fail-closed')]
    public function theTransactionDoesNotOpenWithoutItsTenant(): void
    {
        $strategy   = new RecordingTenantStrategy(requiresTransaction: true);
        $connection = $this->connect(strategy: $strategy);
        $connection->setTenantId('t1');
        $strategy->activationFailure = new \RuntimeException('The setting is refused.');

        try {
            $connection->beginTransaction();
            self::fail('A transaction opened without its tenant.');
        } catch (RlsActivationFailedException $refused) {
            self::assertSame($strategy->activationFailure, $refused->getPrevious());
        }
        self::assertFalse($connection->inTransaction());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aDumpOfItsConfigurationHidesThePassword(): void
    {
        $dump = print_r(new ConnectionConfig('pgsql:host=db', 'shop', 'hunter2'), true);

        self::assertStringNotContainsString('hunter2', $dump);
        self::assertStringContainsString('pgsql:host=db', $dump);
    }

    #[Test]
    public function locksAreReleasedWhenTheOutermostTransactionEnds(): void
    {
        $strategy   = new RecordingTenantStrategy(requiresTransaction: true);
        $connection = $this->connect(strategy: $strategy);

        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->commit();
        self::assertSame(0, $strategy->releases, 'releasing a savepoint keeps the locks');
        $connection->commit();
        self::assertSame(1, $strategy->releases);

        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->rollBack();
        self::assertSame(1, $strategy->releases, 'rolling back to a savepoint keeps the locks');
        $connection->rollBack();
        self::assertSame(2, $strategy->releases);
        self::assertFalse($connection->inTransaction());
    }

    #[Test]
    public function aSavepointRollbackUndoesOnlyTheInnerWork(): void
    {
        $connection = $this->connect();
        $connection->execute('CREATE TABLE t (n INTEGER)');

        $connection->beginTransaction();
        $connection->execute('INSERT INTO t (n) VALUES (1)');
        $connection->beginTransaction();
        $connection->execute('INSERT INTO t (n) VALUES (2)');
        $connection->rollBack();
        $connection->beginTransaction();
        $connection->execute('INSERT INTO t (n) VALUES (3)');
        $connection->commit();
        $connection->commit();

        self::assertSame([['n' => 1], ['n' => 3]], $connection->fetchAll('SELECT n FROM t ORDER BY n'));
    }

    #[Test]
    public function locksAreReleasedEvenWhenTheCommitFails(): void
    {
        $strategy   = new RecordingTenantStrategy(requiresTransaction: true);
        $connection = $this->connect(strategy: $strategy);
        $connection->execute('PRAGMA foreign_keys = ON');
        $connection->execute('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
        $connection->execute('CREATE TABLE child (parent_id INTEGER REFERENCES parent (id) DEFERRABLE INITIALLY DEFERRED)');

        $ran = false;
        $connection->beginTransaction();
        $connection->afterCommit(static function () use (&$ran): void {
            $ran = true;
        });
        $connection->execute('INSERT INTO child (parent_id) VALUES (99)');

        try {
            $connection->commit();
            self::fail('the deferred foreign key let the commit through');
        } catch (TransactionException $e) {
            self::assertSame(5231, $e->getCode());
        }
        self::assertSame(1, $strategy->releases);
        self::assertFalse($connection->inTransaction());
        self::assertSame([], $connection->fetchAll('SELECT parent_id FROM child'));

        $connection->beginTransaction();
        $connection->execute('INSERT INTO parent (id) VALUES (99)');
        $connection->execute('INSERT INTO child (parent_id) VALUES (99)');
        $connection->commit();

        self::assertSame([['parent_id' => 99]], $connection->fetchAll('SELECT parent_id FROM child'));
        self::assertFalse($ran);
    }

    #[Test]
    public function aTenantIsActivatedAtOnceWhenItsStrategyNeedsNoTransaction(): void
    {
        $strategy   = new RecordingTenantStrategy(requiresTransaction: false);
        $connection = $this->connect(strategy: $strategy);

        $connection->setTenantId('t1');

        self::assertSame(['t1'], $strategy->activations);
    }

    #[Test]
    public function theGivenRetryPolicyDecidesFromTheFirstAttempt(): void
    {
        $policy     = new RecordingRetryPolicy(retries: 1);
        $connection = $this->connect(retryPolicy: $policy);

        try {
            $connection->fetchOne('SELECT * FROM missing');
            self::fail('the query succeeded');
        } catch (QueryException) {
        }

        self::assertSame([1, 2], $policy->attempts, 'asked after the first failure, retried once, then asked again');
    }

    #[Test]
    public function aRetryRunsOnAFreshConnectionAfterTheDelay(): void
    {
        $policy     = new RecordingRetryPolicy(retries: 1, delayMilliseconds: 20);
        $connection = $this->connect(retryPolicy: $policy);
        $connection->execute('PRAGMA query_only = ON');

        $start = hrtime(true);
        $connection->execute('CREATE TABLE t (n INTEGER)');

        self::assertSame([1], $policy->attempts, 'the read-only connection was replaced, so the retry succeeded');
        self::assertGreaterThanOrEqual(20.0, (hrtime(true) - $start) / 1e6);
    }

    #[Test]
    public function nothingIsRetriedInsideATransaction(): void
    {
        $policy     = new RecordingRetryPolicy(retries: 5);
        $connection = $this->connect(retryPolicy: $policy);
        $connection->beginTransaction();

        try {
            $connection->execute('INSERT INTO missing VALUES (1)');
            self::fail('the statement succeeded');
        } catch (QueryException) {
        }

        self::assertSame([], $policy->attempts);
        self::assertTrue($connection->inTransaction());
    }

    #[Test]
    public function aFailedRollbackQuarantinesTheConnection(): void
    {
        $connection = $this->connect();
        $connection->beginTransaction();
        $connection->execute('ROLLBACK');

        try {
            $connection->rollBack();
            self::fail('rollback unexpectedly succeeded');
        } catch (TransactionException) {
            self::assertFalse($connection->ping());
        }

        foreach ([
            $connection->beginTransaction(...),
            $connection->reconnect(...),
            static fn() => $connection->fetchOne('SELECT 1'),
            static fn() => $connection->lastInsertId(),
            static fn() => $connection->setTenantId('another-tenant'),
            static fn() => $connection->afterCommit(static fn() => self::fail('quarantined callback ran')),
        ] as $operation) {
            try {
                $operation();
                self::fail('quarantined connection accepted an operation');
            } catch (ConnectionQuarantinedException) {
                self::assertFalse($connection->ping());
            }
        }
    }

    #[Test]
    public function aLostCommitAcknowledgementQuarantinesTheConnection(): void
    {
        $native = new class ('sqlite::memory:') extends \PDO {
            #[\Override]
            public function commit(): bool
            {
                parent::commit();
                throw new \PDOException('Simulated lost commit acknowledgement');
            }
        };
        $connection = new Connection(config: static fn(): \PDO => $native);
        $connection->execute('CREATE TABLE committed_rows (id INTEGER PRIMARY KEY)');
        $connection->beginTransaction();
        $connection->execute('INSERT INTO committed_rows VALUES (1)');
        $connection->afterCommit(static fn() => self::fail('Uncertain commit ran a callback'));

        try {
            $connection->commit();
            self::fail('The lost acknowledgement must be reported.');
        } catch (\KaririCode\ORM\Exception\CommitFailedException $failure) {
            self::assertTrue($failure->outcomeUnknown);
            self::assertFalse($connection->inTransaction());
            self::assertFalse($connection->ping());
        }

        // The server committed even though the application received an error.
        $count = $native->query('SELECT COUNT(*) FROM committed_rows');
        self::assertInstanceOf(\PDOStatement::class, $count);
        self::assertSame(1, $count->fetchColumn());
        $this->expectException(ConnectionQuarantinedException::class);
        $connection->ensureConnected();
    }

    #[Test]
    public function aFactoryThatReturnsAPdoInsideATransactionIsRefused(): void
    {
        $native = new \PDO('sqlite::memory:');
        $native->beginTransaction();

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('The connection factory returned no PDO, or a PDO inside a transaction.');
        (new Connection(config: static fn(): \PDO => $native))->driverName();
    }

    #[Test]
    public function aCommitTransportFailureDoesNotTrustPdoReportingAnOpenTransaction(): void
    {
        $native = new class ('sqlite::memory:') extends \PDO {
            public int $rollbackCalls = 0;

            #[\Override]
            public function commit(): bool
            {
                throw new \PDOException('server closed the connection unexpectedly');
            }

            #[\Override]
            public function rollBack(): bool
            {
                ++$this->rollbackCalls;
                return parent::rollBack();
            }
        };
        $connection = new Connection(config: static fn(): \PDO => $native);
        $connection->beginTransaction();

        try {
            $connection->commit();
            self::fail('A dropped commit reply must be reported.');
        } catch (\KaririCode\ORM\Exception\CommitFailedException $failure) {
            self::assertTrue($failure->outcomeUnknown);
        }

        self::assertSame(0, $native->rollbackCalls);
        self::assertFalse($connection->ping());
    }

    #[Test]
    public function aFailedCompensationPreservesTheCommitAndRollbackErrorsAndDiscardsTheHandle(): void
    {
        $reference = null;
        $connection = new Connection(config: static function () use (&$reference): \PDO {
            $pdo = new class ('sqlite::memory:') extends \PDO {
                #[\Override]
                public function commit(): bool
                {
                    throw new \PDOException('commit acknowledgement missing');
                }

                #[\Override]
                public function rollBack(): bool
                {
                    throw new \PDOException('rollback transport failure');
                }
            };
            $reference = \WeakReference::create($pdo);

            return $pdo;
        });
        $connection->beginTransaction();

        try {
            $connection->commit();
            self::fail('Unconfirmed commit did not raise an exception');
        } catch (\KaririCode\ORM\Exception\RollbackFailedException $failure) {
            $commit = $failure->getPrevious();
            self::assertInstanceOf(\KaririCode\ORM\Exception\CommitFailedException::class, $commit);
            self::assertTrue($commit->outcomeUnknown);
            self::assertSame('commit acknowledgement missing', $commit->getPrevious()?->getMessage());
            self::assertInstanceOf(\KaririCode\ORM\Exception\RollbackFailedException::class, $failure->cleanupFailure);
            self::assertSame('rollback transport failure', $failure->cleanupFailure->getPrevious()?->getMessage());
        }

        self::assertInstanceOf(\WeakReference::class, $reference);
        self::assertNull($reference->get(), 'the quarantined connection no longer owns a PDO handle');
        self::assertFalse($connection->inTransaction());
        self::assertFalse($connection->ping());
    }

    #[Test]
    public function anAutocommitWriteWithALostReplyIsNeverRetried(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE writes (id INTEGER PRIMARY KEY)');
        $statementClass = new class extends \PDOStatement {
            /** @phpstan-param array<array-key, mixed>|null $params */
            #[\Override]
            public function execute(?array $params = null): bool
            {
                parent::execute($params);
                throw new \PDOException('lost connection');
            }
        };
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [$statementClass::class]);
        $policy = new RecordingRetryPolicy(retries: 1);
        $connection = new Connection(config: static fn(): \PDO => $pdo, retryPolicy: $policy);

        try {
            $connection->execute('INSERT INTO writes VALUES (1)');
            self::fail('The write lost its reply.');
        } catch (QueryException $failure) {
            self::assertSame('08007', $failure->sqlState);
        }

        self::assertSame([], $policy->attempts);
        self::assertFalse($connection->ping());
        $count = $pdo->query('SELECT COUNT(*) FROM writes');
        self::assertInstanceOf(\PDOStatement::class, $count);
        self::assertSame(1, $count->fetchColumn());
    }

    private function connect(
        ?InMemoryQueryLogger $logger = null,
        ?RecordingTenantStrategy $strategy = null,
        ?RecordingRetryPolicy $retryPolicy = null,
    ): Connection {
        return new Connection(
            config: new ConnectionConfig('sqlite::memory:', '', ''),
            tenantStrategy: $strategy,
            queryLogger: $logger,
            retryPolicy: $retryPolicy,
        );
    }
}
