<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection\Fixture;

use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Query\SqlFragment;

/** Counts what Connection asks of its tenant strategy, and fails when told to. */
final class RecordingTenantStrategy implements TenantStrategy
{
    /** @var list<string> */
    public array $activations = [];

    public int $releases = 0;

    public ?\RuntimeException $activationFailure = null;

    public ?\RuntimeException $releaseFailure = null;

    public function __construct(private readonly bool $requiresTransaction) {}

    #[\Override]
    public function activate(DatabaseConnection $connection, string $tenantId): void
    {
        $this->activations[] = $tenantId;
        if ($this->activationFailure !== null) {
            throw $this->activationFailure;
        }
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
        if ($this->releaseFailure !== null) {
            throw $this->releaseFailure;
        }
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
