<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Concurrency;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\Strategy\MySqlTenantStrategy;
use KaririCode\ORM\Exception\TransactionException;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\Test;

final class MySqlAdvisoryLockTest extends AdvisoryLockTestCase
{
    protected function connect(): Connection
    {
        return Databases::mysql($this, strategy: new MySqlTenantStrategy(lockTimeoutSeconds: 1));
    }

    #[Test]
    public function takingTheSameLockTwiceDoesNotLeakItIntoTheNextRequest(): void
    {
        $a = $this->connect();
        $b = $this->connect();
        $a->beginTransaction();
        $a->acquireAdvisoryLock(778);
        self::assertTrue($a->tryAdvisoryLock(778));
        $a->commit();
        $b->beginTransaction();
        try {
            self::assertTrue($b->tryAdvisoryLock(778));
        } finally {
            $b->rollBack();
        }
    }

    #[Test]
    public function acquireTimeoutThrowsInsteadOfProceeding(): void
    {
        $a = $this->connect();
        $b = $this->connect();
        $a->beginTransaction();
        $a->acquireAdvisoryLock(777);
        $b->beginTransaction();

        try {
            $b->acquireAdvisoryLock(777);
            self::fail('TransactionException expected');
        } catch (TransactionException $e) {
            self::assertSame(5234, $e->getCode());
        } finally {
            $b->rollBack();
            $a->commit();
        }
    }
}
