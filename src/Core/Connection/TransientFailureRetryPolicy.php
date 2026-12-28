<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Connection;

use KaririCode\Contract\Resilience\RetryPolicy;

// ── TransientFailureRetryPolicy ──────────────────────────────────────

/**
 * RetryPolicy for dropped connections: retries a statement whose PDO error
 * message names a transient failure, with exponential backoff.
 *
 * The defaults allow 3 attempts in all, sleeping 50 ms, then 100 ms,
 * capped at 2000 ms; the message is matched case-insensitively against a
 * fixed list ("server has gone away", "connection reset", "broken pipe",
 * …) plus additionalPatterns. Connection consults it only outside a
 * transaction and reconnects before each retry. noRetry() gives one
 * attempt.
 *
 * Preconditions: a transaction lost to a connection error is replayed by
 * the caller, with its business logic; the ORM cannot replay it.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; Connection does the sleeping.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\TransientFailureRetryPolicy;
 *
 * $policy = new TransientFailureRetryPolicy(maxAttempts: 5, additionalPatterns: ['deadlock']);
 * $gone = new RuntimeException('MySQL server has gone away');
 *
 * assert($policy->shouldRetry($gone, attempt: 1) && !$policy->shouldRetry($gone, attempt: 5));
 * assert($policy->delayMilliseconds($gone, attempt: 3) === 200);
 * assert($policy->isRetryable('Deadlock found when trying to get lock'));
 * ```
 *
 * References: SPEC-001 §6.3.
 *
 * @api
 */
final class TransientFailureRetryPolicy implements RetryPolicy
{
    /**
     * PDO error substrings that indicate a transient connection failure.
     * Checked case-insensitively against the PDOException message.
     *
     * @var list<string>
     */
    private const RETRYABLE_PATTERNS = [
        'server has gone away',
        'server closed the connection unexpectedly',
        'no connection to the server',
        'connection refused',
        'could not connect',
        'lost connection',
        'broken pipe',
        'connection reset',
        'ssl connection has been closed',
        'socket closed',
        'no route to host',
        'connection timed out',
    ];

    public function __construct(
        /** Maximum total attempts (first try counts as attempt 1). */
        public readonly int   $maxAttempts       = 3,
        /** Base backoff in milliseconds — doubles on each retry. */
        public readonly int   $baseBackoffMs      = 50,
        /** Hard ceiling for backoff regardless of exponential growth. */
        public readonly int   $maxBackoffMs       = 2_000,
        /**
         * Additional patterns to treat as retryable.
         *
         * @var list<string>
         */
        public readonly array $additionalPatterns = [],
    ) {}

    #[\Override]
    public function shouldRetry(\Throwable $error, int $attempt): bool
    {
        return $attempt < $this->maxAttempts && $this->isRetryable($error->getMessage());
    }

    #[\Override]
    public function delayMilliseconds(\Throwable $error, int $attempt): int
    {
        return intdiv($this->backoffUs($attempt), 1000);
    }

    public function isRetryable(string $errorMessage): bool
    {
        $lower = strtolower($errorMessage);

        foreach ([...self::RETRYABLE_PATTERNS, ...$this->additionalPatterns] as $pattern) {
            if (str_contains($lower, strtolower($pattern))) {
                return true;
            }
        }

        return false;
    }

    /** Backoff before the retry after attempt $attempt (1-based), in microseconds. */
    public function backoffUs(int $attempt): int
    {
        $ms = min($this->baseBackoffMs * (2 ** ($attempt - 1)), $this->maxBackoffMs);
        return $ms * 1_000;
    }

    public static function noRetry(): self
    {
        return new self(maxAttempts: 1);
    }
}
