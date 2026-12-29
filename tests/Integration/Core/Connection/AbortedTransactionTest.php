<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\CommitFailedException;
use KaririCode\ORM\Exception\ConnectionQuarantinedException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Exception\RollbackFailedException;
use KaririCode\ORM\Tests\Integration\Core\Connection\Fixture\InnoDbLikePdo;
use KaririCode\ORM\Tests\Integration\Core\Connection\Fixture\PostgreSqlLikePdo;
use KaririCode\ORM\Tests\Integration\Core\Connection\Fixture\RecordingTenantStrategy;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\CountryFixture;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── AbortedTransactionTest ───────────────────────────────────────────

/**
 * The database ends a transaction under the work, or gives it up, and the
 * work goes on (ADR-026). SQLite answers here like InnoDB and like
 * PostgreSQL; MySqlDeadlockTest and PostgreSqlAbortedTransactionTest ask the
 * servers.
 */
final class AbortedTransactionTest extends TestCase
{
    private const string DEADLOCK = 'UPDATE counters SET n = 2';

    private RecordingTenantStrategy $strategy;

    #[Test]
    #[Group('fail-closed')]
    public function nothingThatTheWorkWritesAfterADeadlockStays(): void
    {
        $pdo = new InnoDbLikePdo();
        $db  = $this->connect($pdo);

        $db->beginTransaction();
        $db->execute('INSERT INTO invoices (total) VALUES (1)');
        $deadlock = $this->deadlock($db, $pdo);
        $refused  = self::failureOf(static fn(): int => $db->execute('INSERT INTO invoices (total) VALUES (2)'));

        self::assertSame(['40001', '25P02'], [$deadlock->sqlState, $refused->sqlState]);
        self::assertSame($deadlock, $refused->getPrevious(), 'the refusal names the failure that cost the transaction');
        self::assertStringContainsString('INSERT INTO invoices', $refused->getMessage());
        self::assertTrue($db->inTransaction(), 'until the one who opened it ends it');

        $db->rollBack();

        self::assertFalse($db->inTransaction());
        self::assertSame([], $this->invoices($db));
        self::assertSame(1, $this->strategy->releases, 'locks of the session outlive the transaction on MySQL');

        $db->beginTransaction();
        $db->execute('INSERT INTO invoices (total) VALUES (3)');
        $db->commit();

        self::assertSame([3], $this->invoices($db), 'and the connection goes on');
    }

    /** @param \Closure(Connection): mixed $statement */
    #[Test]
    #[DataProvider('everyWayToAsk')]
    #[Group('fail-closed')]
    public function everyStatementIsRefusedUntilTheRollback(\Closure $statement): void
    {
        $pdo = new InnoDbLikePdo();
        $db  = $this->connect($pdo);

        $db->beginTransaction();
        $this->deadlock($db, $pdo);

        self::assertSame('25P02', self::failureOf(static fn(): mixed => $statement($db))->sqlState);

        $db->rollBack();
        $db->beginTransaction();
        $statement($db);

        self::assertTrue($db->inTransaction());
    }

    /** @return iterable<string, array{\Closure(Connection): mixed}> */
    public static function everyWayToAsk(): iterable
    {
        yield 'execute' => [static fn(Connection $db): int => $db->execute(self::DEADLOCK)];
        yield 'fetchAll' => [static fn(Connection $db): array => $db->fetchAll('SELECT n FROM counters')];
        yield 'fetchOne' => [static fn(Connection $db): ?array => $db->fetchOne('SELECT n FROM counters')];
        yield 'fetchGenerator' => [static fn(Connection $db): array => iterator_to_array($db->fetchGenerator('SELECT n FROM counters'))];
        yield 'a savepoint' => [static fn(Connection $db) => $db->beginTransaction()];
    }

    /** @param \Closure(Connection, \PDO): \Throwable $abort */
    #[Test]
    #[DataProvider('everyWayToLoseIt')]
    #[Group('fail-closed')]
    public function aCommitOfWhatTheDatabaseGaveUpIsRefused(\PDO $pdo, \Closure $abort): void
    {
        $db    = $this->connect($pdo);
        $calls = [];

        $db->beginTransaction();
        $db->afterCommit(static function () use (&$calls): void {
            $calls[] = 'committed';
        });
        $db->onTransactionDiscard('test', static function () use (&$calls): void {
            $calls[] = 'discarded';
        });
        $db->execute('INSERT INTO invoices (total) VALUES (1)');
        $failure = $abort($db, $pdo);

        try {
            $db->commit();
            self::fail('a commit that did not happen was taken for one');
        } catch (CommitFailedException $refused) {
            self::assertFalse($refused->outcomeUnknown, 'nothing of it was committed');
            self::assertSame($failure, $refused->getPrevious());
        }

        self::assertSame(['discarded'], $calls);
        self::assertFalse($db->inTransaction());
        self::assertSame(1, $this->strategy->releases);
        self::assertSame([], $this->invoices($db));
    }

    /** @return iterable<string, array{\PDO, \Closure(Connection, \PDO): \Throwable}> */
    public static function everyWayToLoseIt(): iterable
    {
        yield 'a deadlock of InnoDB' => [new InnoDbLikePdo(), static function (Connection $db, \PDO $pdo): \Throwable {
            self::assertInstanceOf(InnoDbLikePdo::class, $pdo);
            $pdo->deadlockAt = self::DEADLOCK;

            return self::failureOf(static fn(): int => $db->execute(self::DEADLOCK));
        }];
        yield 'any failure on PostgreSQL' => [new PostgreSqlLikePdo(), static fn(Connection $db): \Throwable => self::failureOf(static fn(): int => $db->execute('DELETE FROM nowhere'))];
        yield 'a rollback of SQLite' => [new \PDO('sqlite::memory:'), static function (Connection $db): \Throwable {
            $db->execute('INSERT INTO counters (id, n) VALUES (2, 0)');

            return self::failureOf(static fn(): int => $db->execute('INSERT OR ROLLBACK INTO counters (id, n) VALUES (2, 0)'));
        }];
    }

    /** InnoDB takes the savepoints with the transaction, so no level can be saved, and each owner still ends its own. */
    #[Test]
    public function aDeadlockInsideASavepointEndsEveryLevel(): void
    {
        $pdo       = new InnoDbLikePdo();
        $db        = $this->connect($pdo);
        $discarded = [];
        $discard   = static function (string $level) use (&$discarded): \Closure {
            return static function () use (&$discarded, $level): void {
                $discarded[] = $level;
            };
        };

        $db->beginTransaction();
        $db->onTransactionDiscard('outer', $discard('outer'));
        $db->execute('INSERT INTO invoices (total) VALUES (1)');
        $db->beginTransaction();
        $db->onTransactionDiscard('inner', $discard('inner'));
        $this->deadlock($db, $pdo);

        self::assertSame('25P02', self::failureOf($db->commit(...))->sqlState, 'the savepoint cannot be released');
        $db->rollBack();
        self::assertTrue($db->inTransaction());
        self::assertSame([0, ['inner']], [$this->strategy->releases, $discarded]);
        self::assertSame('25P02', self::failureOf(static fn(): int => $db->execute('INSERT INTO invoices (total) VALUES (2)'))->sqlState);
        $db->rollBack();
        self::assertFalse($db->inTransaction());
        self::assertSame(['inner', 'outer'], $discarded);

        $db->beginTransaction();
        $db->execute('INSERT INTO invoices (total) VALUES (3)');
        $db->rollBack();

        self::assertSame([], $this->invoices($db), 'the next transaction is one again');
    }

    /** A flush inside transactional() is a savepoint, so this is the deadlock that an application meets. */
    #[Test]
    public function aDeadlockInAFlushIsReplayed(): void
    {
        $pdo = new InnoDbLikePdo();
        $db  = $this->connect($pdo);
        $db->execute('CREATE TABLE wt_countries (id INTEGER PRIMARY KEY, name TEXT)');
        $session  = SessionFactory::create($db);
        $attempts = 0;
        $pdo->deadlockAt = 'INSERT INTO wt_countries';

        $session->retryTransaction(static function () use ($session, &$attempts): void {
            ++$attempts;
            $session->persist(new CountryFixture(1, 'Brazil'));
        });

        self::assertSame(2, $attempts);
        self::assertSame([['id' => 1, 'name' => 'Brazil']], $db->fetchAll('SELECT id, name FROM wt_countries'));
        self::assertFalse($db->inTransaction());
    }

    /** PostgreSQL keeps the savepoint, and goes on from there. */
    #[Test]
    public function aSavepointSavesTheRestOnPostgreSql(): void
    {
        $db = $this->connect(new PostgreSqlLikePdo());

        $db->beginTransaction();
        $db->execute('INSERT INTO invoices (total) VALUES (1)');
        $db->beginTransaction();
        $failure = self::failureOf(static fn(): int => $db->execute('DELETE FROM nowhere'));
        self::assertSame($failure, self::failureOf(static fn(): int => $db->execute('INSERT INTO invoices (total) VALUES (2)'))->getPrevious());
        $db->rollBack();
        $db->execute('INSERT INTO invoices (total) VALUES (3)');
        $db->commit();

        self::assertSame([1, 3], $this->invoices($db));
    }

    /** A duplicate key, a lock wait that takes too long, or an error of PDO that no server heard of. */
    #[Test]
    #[TestWith([new InnoDbLikePdo(), 'DELETE FROM nowhere'])]
    #[TestWith([new PostgreSqlLikePdo(), 'never sent'])]
    #[TestWith([new PostgreSqlLikePdo(), 'never sent, and without details'])]
    #[TestWith([new \PDO('sqlite::memory:'), 'DELETE FROM nowhere'])]
    public function aFailureThatLeavesTheTransactionChangesNothing(\PDO $pdo, string $statement): void
    {
        $db = $this->connect($pdo);

        $db->beginTransaction();
        $db->execute('INSERT INTO invoices (total) VALUES (1)');
        self::failureOf(static fn(): int => $db->execute($statement));
        $db->execute('INSERT INTO invoices (total) VALUES (2)');
        $db->commit();

        self::assertSame([1, 2], $this->invoices($db));
    }

    /** How a statement can begin, and what MySQL does before one that does not begin so. */
    #[Test]
    #[TestWith(['CALL raise_total()'])]
    #[TestWith(["  /* invoices\n */ -- of today\n (SELECT total FROM invoices) UNION (SELECT 1)"])]
    #[TestWith(["# invoices\nwith t AS (SELECT 1) SELECT * FROM t"])]
    #[TestWith(['REPLACE INTO invoices VALUES (1, 1)'])]
    #[TestWith(["LOAD  DATA LOCAL INFILE 'invoices.csv' INTO TABLE invoices"])]
    public function everyStatementThatReadsOrWritesDataCanMeetADeadlock(string $statement): void
    {
        $pdo = new InnoDbLikePdo();
        $db  = $this->connect($pdo);

        $db->beginTransaction();
        $pdo->deadlockAt = $statement;
        self::failureOf(static fn(): int => $db->execute($statement));

        self::assertSame('25P02', self::failureOf(static fn(): int => $db->execute('INSERT INTO invoices (total) VALUES (1)'))->sqlState);
    }

    /** MySQL commits what is open before it changes a schema, so this one was not rolled back. */
    #[Test]
    public function aStatementThatCommitsBeforeItFailsIsNotTakenForARollback(): void
    {
        $db = $this->connect(new InnoDbLikePdo());

        $db->beginTransaction();
        $db->execute('INSERT INTO invoices (total) VALUES (1)');
        self::assertSame('42000', self::failureOf(static fn(): int => $db->execute('ALTER TABLE invoices DROP COLUMN gone'))->sqlState);
        // A migration goes on from here, and so does this one: what is in it commits by itself.
        $db->execute('INSERT INTO invoices (total) VALUES (2)');
        self::failureOf(static fn(): int => $db->execute('DELETE FROM nowhere'));
        self::assertSame([1, 2], $this->invoices($db));

        try {
            $db->rollBack();
            self::fail('there was nothing left to roll back');
        } catch (RollbackFailedException) {
        }

        $this->expectException(ConnectionQuarantinedException::class);
        $db->fetchAll('SELECT total FROM invoices');
    }

    #[Test]
    public function aStatementThatChangesTheSchemaAsksNobody(): void
    {
        $pdo = new InnoDbLikePdo();
        $db  = $this->connect($pdo);

        $db->beginTransaction();
        self::failureOf(static fn(): int => $db->execute('ALTER TABLE invoices DROP COLUMN gone'));
        $db->rollBack();

        self::assertSame([0, []], [$pdo->questions, $this->invoices($db)]);
    }

    /** The body of a migration that meets a deadlock is rolled back with the transaction that was opened for its history. */
    #[Test]
    public function theTransactionOfAMigrationEndsToo(): void
    {
        $pdo = new InnoDbLikePdo();
        $db  = $this->connect($pdo);

        $db->beginTransaction();
        $this->deadlock($db, $pdo);
        $db->resumeMigrationTransaction();
        $db->rollBack();

        self::assertFalse($pdo->inTransaction());
    }

    /** Not even when the application opened one on its own handle: the connection does not hear of its end. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function outsideATransactionNobodyIsAsked(bool $isOpenOnTheHandle): void
    {
        $pdo = new InnoDbLikePdo();
        $db  = $this->connect($pdo);
        if ($isOpenOnTheHandle) {
            $pdo->beginTransaction();
        }

        $this->deadlock($db, $pdo);
        $db->execute('INSERT INTO invoices (total) VALUES (1)');

        self::assertSame(0, $pdo->questions);
        self::assertSame([1], $this->invoices($db));
    }

    private function connect(\PDO $pdo): Connection
    {
        $this->strategy = new RecordingTenantStrategy(requiresTransaction: true);
        $db = new Connection(static fn(): \PDO => $pdo, $this->strategy);
        $db->execute('CREATE TABLE invoices (id INTEGER PRIMARY KEY, total INTEGER)');
        $db->execute('CREATE TABLE counters (id INTEGER PRIMARY KEY, n INTEGER)');

        return $db;
    }

    private function deadlock(Connection $db, InnoDbLikePdo $pdo): QueryException
    {
        $pdo->deadlockAt = self::DEADLOCK;

        return self::failureOf(static fn(): int => $db->execute(self::DEADLOCK));
    }

    /** @return list<mixed> */
    private function invoices(Connection $db): array
    {
        return array_column($db->fetchAll('SELECT total FROM invoices ORDER BY id'), 'total');
    }

    /** @param \Closure(): mixed $statement */
    private static function failureOf(\Closure $statement): QueryException
    {
        try {
            $statement();
        } catch (QueryException $failure) {
            return $failure;
        }

        self::fail('The statement was accepted.');
    }
}
