<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Flush;

use KaririCode\ORM\Contract\FlushListener;
use KaririCode\ORM\Exception\FlushListenerException;

// ── FlushListenerRegistry ────────────────────────────────────────────

/**
 * Ordered list of FlushListener observers that UnitOfWork notifies before
 * and after each flush that writes something.
 *
 * firePreFlush() runs before the transaction and lets an exception through,
 * which aborts the flush. firePostFlush() runs after the outermost commit
 * and the post-callbacks, with the domain events the flush wrote to the
 * outbox, calls every listener even when some throw, then throws one
 * FlushListenerException that counts the failures and chains the first.
 * deregister() removes every registration of that instance.
 *
 * Preconditions: listeners may be registered more than once and then run
 * once per registration.
 *
 * Thread-safety: one registry per Session; not shared between coroutines.
 *
 * Side effects: none of its own; those of the listeners.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\FlushListener;
 * use KaririCode\ORM\Core\Flush\FlushListenerRegistry;
 *
 * $audit = new class implements FlushListener {
 *     public int $pending = 0;
 *
 *     public function preFlush(array $pendingChanges): void
 *     {
 *         $this->pending = count($pendingChanges['deletes']);
 *     }
 *
 *     public function postFlush(array $flushedChanges): void {}
 * };
 * $registry = new FlushListenerRegistry();
 * $registry->register($audit);
 * $registry->firePreFlush(['inserts' => [], 'updates' => [], 'deletes' => [new stdClass()]]);
 *
 * assert($audit->pending === 1 && $registry->count() === 1);
 * ```
 *
 * References: SPEC-001 §4.1.
 *
 * @api
 */
final class FlushListenerRegistry
{
    /** @var list<FlushListener> */
    private array $listeners = [];

    public function register(FlushListener $listener): void
    {
        $this->listeners[] = $listener;
    }

    public function deregister(FlushListener $listener): void
    {
        $this->listeners = array_values(
            array_filter($this->listeners, static fn($l) => $l !== $listener),
        );
    }

    /**
     * Fires preFlush on all listeners — called before the flush transaction begins.
     * Any thrown exception propagates immediately, aborting the flush.
     *
     * @param array{
     *   inserts: list<\KaririCode\ORM\Contract\Entity>,
     *   updates: list<\KaririCode\ORM\Contract\Entity>,
     *   deletes: list<\KaririCode\ORM\Contract\Entity>,
     *   restores: list<\KaririCode\ORM\Contract\Entity>,
     *   forceDeletes: list<\KaririCode\ORM\Contract\Entity>
     * } $pendingChanges
     */
    public function firePreFlush(array $pendingChanges): void
    {
        foreach ($this->listeners as $listener) {
            $listener->preFlush($pendingChanges);
        }
    }

    /**
     * Fires postFlush on all listeners — called after the outermost COMMIT.
     * Individual listener exceptions are collected and rethrown as an aggregate
     * after all listeners have been notified (fire-all semantics).
     *
     * @param array{
     *   inserts: list<\KaririCode\ORM\Contract\Entity>,
     *   updates: list<\KaririCode\ORM\Contract\Entity>,
     *   deletes: list<\KaririCode\ORM\Contract\Entity>,
     *   restores: list<\KaririCode\ORM\Contract\Entity>,
     *   forceDeletes: list<\KaririCode\ORM\Contract\Entity>,
     *   events: list<\KaririCode\ORM\Contract\DomainEvent>
     * } $flushedChanges
     */
    public function firePostFlush(array $flushedChanges): void
    {
        $errors = [];
        foreach ($this->listeners as $listener) {
            try {
                $listener->postFlush($flushedChanges);
            } catch (\Throwable $e) {
                $errors[] = $e;
            }
        }

        if ($errors !== []) {
            // Every listener ran; report how many failed, chaining the first cause.
            throw FlushListenerException::postFlushFailed(count($errors), $errors[0]);
        }
    }

    public function count(): int
    {
        return count($this->listeners);
    }
}
