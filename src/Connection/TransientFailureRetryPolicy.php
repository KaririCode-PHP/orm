<?php

declare(strict_types=1);

namespace KaririCode\ORM\Connection;

use KaririCode\Contract\Resilience\RetryPolicy;

// ── TransientFailureRetryPolicy ──────────────────────────────────────

/**
 * Defines retry and reconnection behaviour for transient connection failures.
 *
 * Used by Connection::ensureConnected() and the executeStatement() retry loop
 * to handle "server has gone away", connection resets, and socket timeouts that
 * are common in long-running Swoole / FrankenPHP / RoadRunner workers.
 *
 * ADR-ORM-024: Retries are NOT applied inside an active transaction.
 * A transaction that fails due to a connection error must be replayed by the
 * caller with full business logic — the ORM cannot safely replay mutations.
 *
 * Default profile: 3 attempts, 50 ms initial backoff, exponential ×2.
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

    /** Returns the backoff duration in microseconds for the given attempt number (1-based). */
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
