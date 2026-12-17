<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection\Fixture;

use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Query\SqlFragment;

/** Counts what Connection asks of its tenant strategy. */
final class RecordingTenantStrategy implements TenantStrategy
{
    /** @var list<string> */
    public array $activations = [];

    public int $releases = 0;

    public function __construct(private readonly bool $requiresTransaction) {}

    #[\Override]
    public function activate(DatabaseConnection $connection, string $tenantId): void
    {
        $this->activations[] = $tenantId;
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
    public function releaseAdvisoryLocks(DatabaseConnection $connection): void
    {
        ++$this->releases;
    }

    #[\Override]
    public function requiresTransactionForActivation(): bool
    {
        return $this->requiresTransaction;
    }

    #[\Override]
    public function tenantWhereFragment(string $tenantId, string $tenantColumn = 'tenant_id'): ?SqlFragment
    {
        return null;
    }
}
