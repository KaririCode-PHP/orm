<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Concurrency;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Outbox\OutboxDelivery;
use KaririCode\ORM\Core\Outbox\OutboxRelay;
use KaririCode\ORM\Tests\Support\FrozenClock;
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
        // The first retry is due after one second: on the system clock a slow machine finds it due already
        $clock = new FrozenClock();
        $first = new OutboxRelay($a, $clock);
        $second = new OutboxRelay($b, $clock, maxAttempts: 2);
        $seen = [];
        $publish = static function (string $id) use (&$seen): void {
            $seen[] = $id;
        };
        $result = $first->poll(static function (string $id) use ($second, $publish): void {
            $publish($id);
            self::assertSame(OutboxDelivery::Published, $second->poll($publish));
        });
        self::assertSame(OutboxDelivery::Published, $result);
        self::assertSame(['a', 'b'], $seen);
        $fail = static function (): never {
            throw new \RuntimeException('Broker unavailable');
        };
        self::assertSame(OutboxDelivery::Retry, $second->poll($fail));
        self::assertSame(OutboxDelivery::Idle, $first->poll($publish));
        $clock->advance(1);
        self::assertSame(OutboxDelivery::Dead, $second->poll($fail));
        self::assertSame(OutboxDelivery::Idle, $first->poll($publish));
        self::assertSame('dead', $a->fetchOne("SELECT delivery_state FROM orm_outbox WHERE event_id = 'c'")['delivery_state'] ?? null);
        $a->execute('DROP TABLE orm_outbox');
    }

    #[Test]
    public function aPublisherErrorCostsAnAttemptAndSurfacesAfterTheCommit(): void
    {
        $a = $this->connect();
        $a->execute('DROP TABLE IF EXISTS orm_outbox');
        $a->execute("CREATE TABLE orm_outbox (event_id VARCHAR(40) PRIMARY KEY, event_type VARCHAR(40), payload TEXT, occurred_at INTEGER, delivery_state VARCHAR(16) DEFAULT 'pending', available_at BIGINT DEFAULT 0, attempts INTEGER DEFAULT 0)");
        $a->execute('CREATE INDEX orm_outbox_due ON orm_outbox (delivery_state, available_at, occurred_at, event_id)');
        $a->execute("INSERT INTO orm_outbox (event_id, event_type, payload, occurred_at) VALUES ('e','placed','{}',1)");
        $clock = new FrozenClock();
        $relay = new OutboxRelay($a, $clock);

        try {
            $relay->poll(static function (): never {
                throw new \Error('A bug in the publisher');
            });
            self::fail('The Error of the publisher must surface.');
        } catch (\Error $error) {
            self::assertSame('A bug in the publisher', $error->getMessage());
        }

        $row = $a->fetchOne("SELECT delivery_state, attempts, available_at FROM orm_outbox WHERE event_id = 'e'");
        self::assertSame('pending', $row['delivery_state'] ?? null);
        self::assertEquals(1, $row['attempts'] ?? null);
        self::assertEquals($clock->now()->getTimestamp() + 1, $row['available_at'] ?? null);
        self::assertSame(OutboxDelivery::Idle, $relay->poll(static function (): void {}));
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
