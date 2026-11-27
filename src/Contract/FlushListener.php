<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── FlushListener ────────────────────────────────────────────────────

/**
 * Observer for UnitOfWork flush lifecycle events.
 *
 * Registered via FlushListenerRegistry. Both methods are called in
 * registration order. Exceptions in preFlush bubble up and abort the
 * flush before the transaction starts.
 *
 * postFlush runs AFTER COMMIT (outside the transaction). All postFlush
 * listeners are invoked even if one throws — exceptions are collected and
 * rethrown as a single aggregate after every listener has run. Because the
 * data is already committed, a postFlush failure does NOT roll anything back;
 * it surfaces to the caller for logging/alerting only.
 *
 * Common uses:
 *   - preFlush:  audit gate, quota check, domain invariant validation
 *   - postFlush: invalidate read-model caches, publish integration events
 *
 * ADR-ORM-023: postFlush runs outside the transaction. Never issue writes
 * to the main connection inside postFlush — use the outbox instead.
 */
interface FlushListener
{
    /**
     * Called after behavior hooks but before the transaction starts.
     *
     * @param array{
     *   inserts: list<Entity>,
     *   updates: list<Entity>,
     *   deletes: list<Entity>,
     *   restores: list<Entity>,
     *   forceDeletes: list<Entity>
     * } $pendingChanges
     *
     * @throws \Throwable  aborts the flush when thrown
     */
    public function preFlush(array $pendingChanges): void;

    /**
     * Called after COMMIT succeeds.
     *
     * @param array{
     *   inserts: list<Entity>,
     *   updates: list<Entity>,
     *   deletes: list<Entity>,
     *   restores: list<Entity>,
     *   forceDeletes: list<Entity>
     * } $flushedChanges
     */
    public function postFlush(array $flushedChanges): void;
}
