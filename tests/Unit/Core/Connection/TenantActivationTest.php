<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Connection;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Query\SqlFragment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── TenantActivationTest ─────────────────────────────────────────────

/** Transaction-scoped tenancy must be re-activated by every outermost transaction. */
final class TenantActivationTest extends TestCase
{
    /** @var list<string> */
    private array $activations = [];
    private Connection $connection;

    protected function setUp(): void
    {
        $calls    = &$this->activations;
        $strategy = new class ($calls) implements TenantStrategy {
            /** @param list<string> $calls */
            // @phpstan-ignore property.onlyWritten (the test reads the array through the reference)
            public function __construct(private array &$calls) {}
            public function activate(DatabaseConnection $connection, string $tenantId): void
            {
                $this->calls[] = $tenantId;
            }
            public function acquireAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
            {
                return true;
            }
            public function tryAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
            {
                return true;
            }
            public function releaseAdvisoryLocks(DatabaseConnection $connection): void {}
            public function requiresTransactionForActivation(): bool
            {
                return true;
            }
            public function tenantWhereFragment(string $tenantId, string $tenantColumn = 'tenant_id'): ?SqlFragment
            {
                return null;
            }
        };
        $this->connection = new Connection(new ConnectionConfig('sqlite::memory:', '', ''), $strategy);
    }

    #[Test]
    public function tenantIsActivatedWhenEachOutermostTransactionOpens(): void
    {
        $this->connection->setTenantId('t1');
        self::assertSame([], $this->activations);          // outside a transaction: deferred

        $this->connection->beginTransaction();
        $this->connection->beginTransaction();             // savepoint: no re-activation
        $this->connection->commit();
        $this->connection->commit();
        $this->connection->beginTransaction();
        $this->connection->commit();

        self::assertSame(['t1', 't1'], $this->activations);
    }

    #[Test]
    public function clearedTenantIsNotActivated(): void
    {
        $this->connection->setTenantId('t1');
        $this->connection->clearTenant();
        $this->connection->beginTransaction();
        $this->connection->commit();

        self::assertSame([], $this->activations);
    }
}
