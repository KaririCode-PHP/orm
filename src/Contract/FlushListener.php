<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── FlushListener ────────────────────────────────────────────────────

/**
 * Observer of each flush that writes something: preFlush() before the
 * transaction, postFlush() after the commit and the post-callbacks.
 *
 * Both receive the inserts, updates, deletes, restores and force-deletes of
 * the flush. An exception in preFlush() aborts the flush before any SQL.
 * postFlush() failures do not undo the commit: every listener runs, then
 * one FlushListenerException reports them. Inside Session::transactional()
 * the flush commits a savepoint, so postFlush() runs before the outer
 * COMMIT.
 *
 * Preconditions: postFlush() does not write through the same connection
 * outside a transaction; use the outbox for integration events.
 *
 * Thread-safety: implementation-defined; registered per Session.
 *
 * Side effects: those of the implementation.
 *
 * Example: `$session->addFlushListener(new ReadModelInvalidator($queryCache));`
 *
 * References: SPEC-001 §4.1.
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
