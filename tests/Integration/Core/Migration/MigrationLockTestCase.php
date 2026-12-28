<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Migration;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\MigrationException;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Core\Migration\MigrationRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── MigrationLockTestCase ────────────────────────────────────────────

/**
 * A migration run holds a session lock: while another session holds it the
 * run fails with 5291 after the timeout, and a finished run releases it.
 */
abstract class MigrationLockTestCase extends TestCase
{
    abstract protected function connection(): Connection;

    /** Takes the migration lock on $other, as a concurrent migrator would. */
    abstract protected function hold(Connection $other): void;

    abstract protected function release(Connection $other): void;

    /** Whether $other can take the lock now (and keeps it). */
    abstract protected function tryHold(Connection $other): bool;

    #[Test]
    public function aRunWaitsForTheLockAndReleasesItWhenDone(): void
    {
        $migrator = $this->connection();
        $other    = $this->connection();
        $executor = new MigrationExecutor($migrator, new MigrationRepository($migrator), lockTimeoutSeconds: 1);

        $this->hold($other);
        try {
            $executor->migrate([]);
            self::fail('the run went ahead while another session held the lock');
        } catch (MigrationException $e) {
            self::assertSame(5291, $e->getCode());
        } finally {
            $this->release($other);
        }

        self::assertSame([], $executor->migrate([]));
        self::assertTrue((new MigrationRepository($migrator))->exists(), 'the run made its history');
        self::assertTrue($this->tryHold($other), 'the finished run released the lock');
        $this->release($other);
    }
}
