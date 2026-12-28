<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── FlushListener ────────────────────────────────────────────────────

/**
 * Observer of each flush that writes something: preFlush() before the
 * transaction, postFlush() after the outermost commit and the
 * post-callbacks.
 *
 * Both receive the inserts, updates, deletes, restores and force-deletes of
 * the flush; postFlush() also the domain events the flush drained into the
 * outbox. An exception in preFlush() aborts the flush before any SQL.
 * postFlush() failures do not undo the commit: every listener runs, then
 * one FlushListenerException reports them. Inside Session::transactional()
 * postFlush() waits for the outer COMMIT and never runs when the outer
 * transaction rolls back (DatabaseConnection::afterCommit()).
 *
 * Preconditions: postFlush() does not write through the same connection
 * outside a transaction; use the outbox for integration events.
 *
 * Thread-safety: implementation-defined; registered per Session.
 *
 * Side effects: those of the implementation.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\FlushListener;
 * use KaririCode\ORM\Core\Flush\FlushListenerRegistry;
 *
 * $listener = new class implements FlushListener {
 *     public array $log = [];
 *
 *     public function preFlush(array $pendingChanges): void
 *     {
 *         $this->log[] = 'writing ' . count($pendingChanges['inserts']);
 *     }
 *
 *     public function postFlush(array $flushedChanges): void
 *     {
 *         $this->log[] = 'committed';
 *     }
 * };
 * $listeners = new FlushListenerRegistry();
 * $listeners->register($listener);
 * $listeners->firePreFlush(['inserts' => [], 'updates' => [], 'deletes' => []]);
 *
 * assert($listener->log === ['writing 0']);
 * ```
 *
 * References: SPEC-001 §4.1.
 *
 * @api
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
     * Called after the outermost COMMIT succeeds.
     *
     * @param array{
     *   inserts: list<Entity>,
     *   updates: list<Entity>,
     *   deletes: list<Entity>,
     *   restores: list<Entity>,
     *   forceDeletes: list<Entity>,
     *   events: list<DomainEvent>
     * } $flushedChanges
     */
    public function postFlush(array $flushedChanges): void;
}
