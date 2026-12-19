<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Concurrency;

use KaririCode\ORM\Core\Connection\Connection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── AdvisoryLockTestCase ─────────────────────────────────────────────

/** Two real sessions contend for the same advisory lock. */
abstract class AdvisoryLockTestCase extends TestCase
{
    abstract protected function connect(): Connection;

    #[Test]
    public function aSecondWorkerSkipsTheFirstEventAndRetriesFailures(): void
    {
        $a = $this->connect();
        $b = $this->connect();
        $a->execute('DROP TABLE IF EXISTS orm_outbox');
        $a->execute("CREATE TABLE orm_outbox (event_id VARCHAR(40) PRIMARY KEY, event_type VARCHAR(40), payload TEXT, occurred_at INTEGER, delivery_state VARCHAR(16) DEFAULT 'pending', available_at BIGINT DEFAULT 0, attempts INTEGER DEFAULT 0)");
        $a->execute('CREATE INDEX orm_outbox_due ON orm_outbox (delivery_state, available_at, occurred_at, event_id)');
        $a->execute("INSERT INTO orm_outbox (event_id, event_type, payload, occurred_at) VALUES ('a','placed','{}',1), ('b','placed','{}',2), ('c','placed','{}',3)");
        $first = new \KaririCode\ORM\Core\Outbox\OutboxRelay($a);
        $second = new \KaririCode\ORM\Core\Outbox\OutboxRelay($b, maxAttempts: 2);
        $seen = [];
        $publish = static function (string $id) use (&$seen): void {
            $seen[] = $id;
        };
        $result = $first->poll(static function (string $id) use ($second, $publish): void {
            $publish($id);
            self::assertSame('published', $second->poll($publish));
        });
        self::assertSame('published', $result);
        self::assertSame(['a', 'b'], $seen);
        $fail = static function (): never {
            throw new \RuntimeException('Broker unavailable');
        };
        self::assertSame('retry', $second->poll($fail));
        self::assertSame('idle', $first->poll($publish));
        $a->execute("UPDATE orm_outbox SET available_at = 0 WHERE event_id = 'c'");
        self::assertSame('dead', $second->poll($fail));
        self::assertSame('idle', $first->poll($publish));
        self::assertSame('dead', $a->fetchOne("SELECT delivery_state FROM orm_outbox WHERE event_id = 'c'")['delivery_state'] ?? null);
        $a->execute('DROP TABLE orm_outbox');
    }

    #[Test]
    public function aLockedRowIsSkippedByAnotherSession(): void
    {
        $a = $this->connect();
        $b = $this->connect();
        $a->execute('DROP TABLE IF EXISTS wt_countries');
        $a->execute('CREATE TABLE wt_countries (id INTEGER PRIMARY KEY, name VARCHAR(12))');
        $a->execute("INSERT INTO wt_countries VALUES (1, 'Brazil')");
        $class = \KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\CountryFixture::class;
        $one = \KaririCode\ORM\Tests\Support\SessionFactory::create($a)->getRepository($class);
        $two = \KaririCode\ORM\Tests\Support\SessionFactory::create($b)->getRepository($class);
        self::assertInstanceOf(\KaririCode\ORM\Core\Repository\AbstractRepository::class, $one);
        self::assertInstanceOf(\KaririCode\ORM\Core\Repository\AbstractRepository::class, $two);
        $a->beginTransaction();
        $b->beginTransaction();
        self::assertTrue($one->lock(1));
        self::assertFalse($two->lock(1, true));
        $a->rollBack();
        self::assertTrue($two->lock(1, true));
        $b->commit();
        $a->execute('DROP TABLE wt_countries');
    }

    #[Test]
    public function aRetryableDatabaseAbortReplaysTheWholeTransaction(): void
    {
        $db = $this->connect();
        $db->execute('CREATE TEMPORARY TABLE retry_test (id INTEGER PRIMARY KEY)');
        $attempts = 0;
        $session = \KaririCode\ORM\Tests\Support\SessionFactory::create($db);
        $session->retryTransaction(static function () use ($db, &$attempts): void {
            $db->execute('INSERT INTO retry_test VALUES (1)');
            if (++$attempts === 1) {
                $db->execute($db->driverName() === 'pgsql'
                    ? "DO $$ BEGIN RAISE EXCEPTION 'abort' USING ERRCODE = '40P01'; END $$"
                    : "SIGNAL SQLSTATE '40001' SET MESSAGE_TEXT = 'abort'");
            }
        });
        self::assertSame(2, $attempts);
        self::assertCount(1, $db->fetchAll('SELECT * FROM retry_test'));
    }

    #[Test]
    public function lockIsHeldUntilTheOwningTransactionEnds(): void
    {
        $a = $this->connect();
        $b = $this->connect();

        $a->beginTransaction();
        $a->acquireAdvisoryLock(424242);

        $b->beginTransaction();
        self::assertFalse($b->tryAdvisoryLock(424242), 'lock must be exclusive while A holds it');
        $b->rollBack();

        $a->commit();                                   // must release the lock on every database

        $b->beginTransaction();
        self::assertTrue($b->tryAdvisoryLock(424242), 'lock must be free after A commits');
        $b->commit();
    }
}
