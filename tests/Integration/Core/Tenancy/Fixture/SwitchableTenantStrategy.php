<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture;

use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Connection\Strategy\MySqlTenantStrategy;
use KaririCode\ORM\Core\Query\SqlFragment;

/** Isolates by WHERE, keeps the tenants it activated, and can refuse to. */
final class SwitchableTenantStrategy implements TenantStrategy
{
    public bool $isAvailable = true;

    /** @var list<string> */
    public array $activated = [];

    public function __construct(private readonly MySqlTenantStrategy $where = new MySqlTenantStrategy()) {}

    #[\Override]
    public function activate(DatabaseConnection $connection, string $tenantId): void
    {
        if (!$this->isAvailable) {
            throw new \RuntimeException('The tenant setting is not available.');
        }
        $this->activated[] = $tenantId;
    }

    #[\Override]
    public function acquireAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
    {
        return true;
    }

    #[\Override]
    public function tryAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
    {
        return true;
    }

    #[\Override]
    public function releaseAdvisoryLocks(DatabaseConnection $connection): void {}

    #[\Override]
    public function requiresTransactionForActivation(): bool
    {
        return false;
    }

    #[\Override]
    public function tenantWhereFragment(string $tenantId, string $tenantColumn = 'tenant_id'): SqlFragment
    {
        return $this->where->tenantWhereFragment($tenantId, $tenantColumn);
    }
}
