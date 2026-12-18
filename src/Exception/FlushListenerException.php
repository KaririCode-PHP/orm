<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── FlushListenerException ───────────────────────────────────────────

/**
 * One or more postFlush listeners failed after the flush committed: nothing
 * was rolled back.
 *
 * Family Runtime; code 5321.
 *
 * Preconditions: every listener has run; the exception counts the failures and
 * chains the first one as previous.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: a listener that throws in postFlush() makes `$session->flush()`
 * throw postFlushFailed().
 *
 * References: Spec V4.3.3 §8.4; SPEC-001 §4.1.
 *
 * @since 4.7.0
 *
 * @api
 */
final class FlushListenerException extends RuntimeBase implements OrmException
{
    /** How many postFlush listeners failed. */
    public private(set) int $failures = 0;

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::PostFlushListenerFailed, message: $message, previous: $previous);
    }

    public static function postFlushFailed(int $failures, \Throwable $first): self
    {
        $failure = new self(message: "{$failures} postFlush listener(s) failed after COMMIT.", previous: $first);
        $failure->failures = $failures;

        return $failure;
    }
}
