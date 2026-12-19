<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

/**
 * Optional connection capability for deduplicating work in one transaction.
 *
 * Keys are visible through active transaction scopes. Releasing a savepoint
 * promotes its keys; rolling it back removes them with their callbacks.
 * There is no state across outer transactions.
 *
 * Preconditions: each key describes one logical operation and is namespaced
 * by its caller; registration requires an open transaction.
 * Thread-safety: confined to the owner of the underlying connection.
 * Side effects: retains a callback until commit or rollback.
 * Example: register one acknowledgement for the same outbox event across flushes.
 * References: ADR-013; SPEC-001 §4.1.
 *
 * @api
 */
interface KeyedCommitCallbacks extends DatabaseConnection
{
    public function hasCommitKey(string $key): bool;

    /** @param \Closure(): void $callback */
    public function afterCommitOnce(string $key, \Closure $callback): bool;

    /**
     * Registers local state invalidation when this boundary is rolled back or
     * becomes unusable. The callback must not throw or perform I/O.
     *
     * @param \Closure(): void $invalidate
     */
    public function onTransactionDiscard(string $key, \Closure $invalidate): void;

}
