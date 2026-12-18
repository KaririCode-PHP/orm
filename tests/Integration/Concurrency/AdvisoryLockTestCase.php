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
