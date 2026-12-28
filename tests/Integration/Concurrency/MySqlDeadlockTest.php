<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Concurrency;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\Strategy\MySqlTenantStrategy;
use KaririCode\ORM\Exception\CommitFailedException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\CountryFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── MySqlDeadlockTest ────────────────────────────────────────────────

/**
 * A real deadlock on MySQL/MariaDB (ORM_TEST_MYSQL_*). The other half is a
 * second process, which changes more rows, so InnoDB rolls back the
 * transaction of the test (ADR-026).
 */
final class MySqlDeadlockTest extends TestCase
{
    /** It takes the rows 2 to 50, says so, and asks for row 1 when it is told to. */
    private const string RIVAL = <<<'PHP'
        $pdo = new PDO(getenv('ORM_TEST_MYSQL_DSN'), getenv('ORM_TEST_MYSQL_USER'), getenv('ORM_TEST_MYSQL_PASSWORD'));
        $pdo->beginTransaction();
        $pdo->exec("UPDATE wt_countries SET name = 'rival' WHERE id > 1");
        echo "ready\n";
        fgets(STDIN);
        $pdo->exec("UPDATE wt_countries SET name = 'rival' WHERE id = 1");
        $pdo->commit();
        PHP;

    private Connection $db;

    /** @var array{resource, array<int, resource>}|null */
    private ?array $rival = null;

    protected function setUp(): void
    {
        $this->db = Databases::mysql($this, strategy: new MySqlTenantStrategy(lockTimeoutSeconds: 0));
        $this->db->execute('DROP TABLE IF EXISTS wt_countries');
        $this->db->execute('DROP TABLE IF EXISTS wt_audit');
        $this->db->execute('CREATE TABLE wt_countries (id INTEGER PRIMARY KEY, name VARCHAR(12)) ENGINE=InnoDB');
        $this->db->execute('CREATE TABLE wt_audit (id INTEGER PRIMARY KEY) ENGINE=InnoDB');
        $this->db->execute('INSERT INTO wt_countries VALUES ' . implode(', ', array_map(static fn(int $id): string => "({$id}, 'first')", range(1, 50))));
    }

    protected function tearDown(): void
    {
        if ($this->rival !== null) {
            array_map(fclose(...), $this->rival[1]);
            proc_close($this->rival[0]);
        }
    }

    #[Test]
    public function nothingThatTheWorkWritesAfterItStays(): void
    {
        $this->db->beginTransaction();
        $this->db->acquireAdvisoryLock(26);
        $this->db->execute('INSERT INTO wt_audit VALUES (1)');
        $deadlock = $this->deadlock();

        try {
            $this->db->execute('INSERT INTO wt_audit VALUES (2)');
            self::fail('the statement would commit by itself');
        } catch (QueryException $refused) {
            self::assertSame(['40001', $deadlock], [$deadlock->sqlState, $refused->getPrevious()]);
        }

        try {
            $this->db->commit();
            self::fail('the database rolled it back');
        } catch (CommitFailedException $refused) {
            self::assertFalse($refused->outcomeUnknown);
        }

        $other = Databases::mysql($this);
        self::assertSame([], $other->fetchAll('SELECT id FROM wt_audit'));
        $other->beginTransaction();
        self::assertTrue($other->tryAdvisoryLock(26), 'its lock is free');
        $other->rollBack();
    }

    #[Test]
    public function theConnectionServesTheNextRequestAfterOneInAFlush(): void
    {
        $this->db->beginTransaction();
        $this->db->beginTransaction();
        $this->deadlock();
        $this->db->rollBack();
        $this->db->rollBack();

        $this->db->beginTransaction();
        $this->db->execute('INSERT INTO wt_audit VALUES (3)');
        $this->db->rollBack();

        self::assertSame([], Databases::mysql($this)->fetchAll('SELECT id FROM wt_audit'));
    }

    #[Test]
    public function oneInAFlushIsReplayed(): void
    {
        $session  = SessionFactory::create($this->db);
        $attempts = 0;

        $session->retryTransaction(function () use ($session, &$attempts): void {
            $second = $session->getRepository(CountryFixture::class)->find(2);
            self::assertInstanceOf(CountryFixture::class, $second);
            $this->db->execute("UPDATE wt_countries SET name = 'test' WHERE id = 1");

            if (++$attempts === 1) {
                $this->startTheRival();
            }

            $second->name = 'test';
        });

        self::assertSame(2, $attempts);
        self::assertSame(['test', 'test', 'rival'], array_column($this->db->fetchAll('SELECT name FROM wt_countries WHERE id < 4 ORDER BY id'), 'name'));
    }

    /**
     * Snapshot isolation, on by default in new versions of MariaDB, rolls all
     * of it back with an SQLSTATE that does not say so. MySQL has none, and
     * changes the newest row.
     */
    #[Test]
    public function aRowThatChangedCostsTheTransactionTooOnMariaDb(): void
    {
        $isMariaDb = $this->db->fetchAll("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'") !== [];
        if ($isMariaDb) {
            $this->db->execute('SET SESSION innodb_snapshot_isolation = ON');
        }

        $this->db->beginTransaction();
        $this->db->execute('INSERT INTO wt_audit VALUES (1)');
        $this->db->fetchAll('SELECT name FROM wt_countries');
        Databases::mysql($this)->execute("UPDATE wt_countries SET name = 'rival' WHERE id = 1");

        $states = [];
        foreach (["UPDATE wt_countries SET name = 'test' WHERE id = 1", 'INSERT INTO wt_audit VALUES (2)'] as $statement) {
            try {
                $this->db->execute($statement);
                $states[] = 'accepted';
            } catch (QueryException $failure) {
                $states[] = $failure->sqlState;
            }
        }

        $this->db->rollBack();
        self::assertSame($isMariaDb ? ['HY000', '25P02'] : ['accepted', 'accepted'], $states);
        self::assertSame([], $this->db->fetchAll('SELECT id FROM wt_audit'));
    }

    /** The test holds row 1 and asks for row 2. */
    private function deadlock(): QueryException
    {
        $this->db->execute("UPDATE wt_countries SET name = 'test' WHERE id = 1");
        $this->startTheRival();

        try {
            $this->db->execute("UPDATE wt_countries SET name = 'test' WHERE id = 2");
        } catch (QueryException $failure) {
            return $failure;
        }

        self::fail('InnoDB rolled the other one back.');
    }

    /** Returns when it waits for row 1, which the test holds. */
    private function startTheRival(): void
    {
        $process = proc_open([PHP_BINARY, '-r', self::RIVAL], [['pipe', 'r'], ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $this->rival = [$process, $pipes];
        self::assertSame("ready\n", fgets($pipes[1]));
        fwrite($pipes[0], "go\n");
        $watch = Databases::mysql($this);

        for ($wait = 0; $wait < 60_000; ++$wait) {
            $running = array_column($watch->fetchAll('SHOW FULL PROCESSLIST'), 'Info');

            if (in_array(needle: "UPDATE wt_countries SET name = 'rival' WHERE id = 1", haystack: $running, strict: true)) {
                return;
            }

            usleep(1_000);
        }

        self::fail('The other transaction never asked for its row.');
    }
}
