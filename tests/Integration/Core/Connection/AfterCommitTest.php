<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── AfterCommitTest ──────────────────────────────────────────────────

/**
 * DatabaseConnection::afterCommit(): callbacks wait for the outermost
 * COMMIT, die with the ROLLBACK of their level, and run all even when one
 * throws (SPEC-001 §6.1).
 */
final class AfterCommitTest extends TestCase
{
    private Connection $connection;

    /** @var list<string> */
    private array $ran = [];

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
    }

    #[Test]
    public function withoutATransactionTheCallbackRunsAtOnce(): void
    {
        $this->connection->afterCommit($this->mark('now'));

        self::assertSame(['now'], $this->ran);
    }

    #[Test]
    public function aCallbackWaitsForTheCommit(): void
    {
        $this->connection->beginTransaction();
        $this->connection->afterCommit($this->mark('first'));
        $this->connection->afterCommit($this->mark('second'));
        self::assertSame([], $this->ran);

        $this->connection->commit();
        self::assertSame(['first', 'second'], $this->ran, 'in registration order');
    }

    #[Test]
    public function aRollbackDropsTheCallbacks(): void
    {
        $this->connection->beginTransaction();
        $this->connection->afterCommit($this->mark('rolled back'));
        $this->connection->rollBack();

        $this->connection->beginTransaction();
        $this->connection->commit();
        self::assertSame([], $this->ran, 'nor does a later transaction run them');
    }

    #[Test]
    public function aSavepointsCallbacksWaitForTheOutermostCommit(): void
    {
        $this->connection->beginTransaction();
        $this->connection->afterCommit($this->mark('outer'));
        $this->connection->beginTransaction();
        $this->connection->afterCommit($this->mark('inner'));
        $this->connection->commit();
        self::assertSame([], $this->ran, 'releasing the savepoint commits nothing');

        $this->connection->commit();
        self::assertSame(['outer', 'inner'], $this->ran);
    }

    #[Test]
    public function aSavepointRollbackDropsOnlyItsOwnCallbacks(): void
    {
        $this->connection->beginTransaction();
        $this->connection->afterCommit($this->mark('outer'));
        $this->connection->beginTransaction();
        $this->connection->afterCommit($this->mark('inner'));
        $this->connection->rollBack();
        $this->connection->beginTransaction();
        $this->connection->afterCommit($this->mark('second inner'));
        $this->connection->commit();
        $this->connection->commit();

        self::assertSame(['outer', 'second inner'], $this->ran);
    }

    #[Test]
    public function everyCallbackRunsAndTheFirstFailureIsRethrown(): void
    {
        $this->connection->beginTransaction();
        $this->connection->afterCommit(static fn() => throw new \RuntimeException('first'));
        $this->connection->afterCommit($this->mark('after the failure'));
        $this->connection->afterCommit(static fn() => throw new \LogicException('second'));

        try {
            $this->connection->commit();
            self::fail('the failure was swallowed');
        } catch (\RuntimeException $e) {
            self::assertSame('first', $e->getMessage());
        }

        self::assertSame(['after the failure'], $this->ran);
        self::assertFalse($this->connection->inTransaction(), 'the commit itself went through');
    }

    #[Test]
    public function aFailedSavepointReleasePreservesItsCallbacks(): void
    {
        $this->connection->beginTransaction();
        $this->connection->afterCommit($this->mark('outer'));
        $this->connection->beginTransaction();
        $this->connection->afterCommit($this->mark('inner'));
        $this->connection->execute('RELEASE SAVEPOINT sp_1');

        try {
            $this->connection->commit();
            self::fail('the missing savepoint was released');
        } catch (\KaririCode\ORM\Exception\QueryException) {
            self::assertTrue($this->connection->inTransaction());
            self::assertSame([], $this->ran);
        }

        $this->connection->execute('SAVEPOINT sp_1');
        $this->connection->commit();
        self::assertSame([], $this->ran);
        $this->connection->commit();
        self::assertSame(['outer', 'inner'], $this->ran);
    }

    #[Test]
    public function aFailedSavepointRollbackPreservesTheOuterBoundary(): void
    {
        $this->connection->beginTransaction();
        $this->connection->afterCommit($this->mark('outer'));
        $this->connection->beginTransaction();
        $this->connection->afterCommit($this->mark('inner'));
        $this->connection->execute('RELEASE SAVEPOINT sp_1');

        try {
            $this->connection->rollBack();
            self::fail('the missing savepoint was rolled back');
        } catch (\KaririCode\ORM\Exception\QueryException) {
            self::assertTrue($this->connection->inTransaction());
        }

        $this->connection->execute('SAVEPOINT sp_1');
        $this->connection->rollBack();
        self::assertTrue($this->connection->inTransaction());
        $this->connection->commit();
        self::assertSame(['outer'], $this->ran);
    }

    /** @return \Closure(): void */
    private function mark(string $name): \Closure
    {
        return function () use ($name): void {
            $this->ran[] = $name;
        };
    }
}
