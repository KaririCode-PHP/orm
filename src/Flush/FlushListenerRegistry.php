<?php

declare(strict_types=1);

namespace KaririCode\ORM\Flush;

use KaririCode\ORM\Contract\FlushListener;
use KaririCode\ORM\Exception\FlushListenerException;

// ── FlushListenerRegistry ────────────────────────────────────────────

/**
 * Ordered collection of flush lifecycle observers.
 *
 * Listeners are invoked in registration order for preFlush and the same
 * order for postFlush. Deregistration by interface — removes the first
 * matching instance.
 *
 * Thread safety: one registry per Session instance. Not shared across
 * Swoole coroutines.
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
     * Fires postFlush on all listeners — called after COMMIT.
     * Individual listener exceptions are collected and rethrown as an aggregate
     * after all listeners have been notified (fire-all semantics).
     *
     * @param array{
     *   inserts: list<\KaririCode\ORM\Contract\Entity>,
     *   updates: list<\KaririCode\ORM\Contract\Entity>,
     *   deletes: list<\KaririCode\ORM\Contract\Entity>,
     *   restores: list<\KaririCode\ORM\Contract\Entity>,
     *   forceDeletes: list<\KaririCode\ORM\Contract\Entity>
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
