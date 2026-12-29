<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Logging;

use KaririCode\ORM\Contract\QueryLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

// ── ApplicationLogQueryLogger ────────────────────────────────────────

/**
 * The ORM's QueryLogger that writes to the application's log, any PSR-3
 * logger: each statement becomes a debug record with the SQL, its duration
 * and the number of bindings, and one that takes at least $slowQueryMs
 * becomes a warning.
 *
 * Binding values are never logged, only their count: they can carry
 * personal data or secrets (E-047). The SQL text is the statement as the
 * ORM wrote it, with placeholders.
 *
 * Preconditions: none; $slowQueryMs null turns slow-query warnings off.
 *
 * Thread-safety: as safe as the logger it writes to.
 *
 * Side effects: writes to the PSR-3 logger.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Logging\ApplicationLogQueryLogger;
 * use Psr\Log\AbstractLogger;
 *
 * $log = new class extends AbstractLogger {
 *     public array $records = [];
 *
 *     public function log($level, string|Stringable $message, array $context = []): void
 *     {
 *         $this->records[] = [$level, (string) $message, $context['bindings']];
 *     }
 * };
 * $logger = new ApplicationLogQueryLogger($log, slowQueryMs: 200.0);
 * $logger->log('SELECT * FROM orders WHERE id = :id', ['id' => 7], durationMs: 350.0);
 *
 * assert($log->records === [['warning', 'Slow SQL statement', 1]]);   // binding values are not logged
 * ```
 *
 * References: ADR-020; PSR-3; SPEC-001 §6.1; Spec V4.3.3 E-047.
 *
 * @api
 */
final class ApplicationLogQueryLogger implements QueryLogger
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ?float          $slowQueryMs = null,
    ) {}

    #[\Override]
    public function log(string $sql, array $bindings, float $durationMs): void
    {
        $slow = $this->slowQueryMs !== null && $durationMs >= $this->slowQueryMs;

        $this->logger->log(
            level: $slow ? LogLevel::WARNING : LogLevel::DEBUG,
            message: $slow ? 'Slow SQL statement' : 'SQL statement',
            context: ['sql' => $sql, 'duration_ms' => round($durationMs, 3), 'bindings' => count($bindings)],
        );
    }
}
