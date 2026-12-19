<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Logging;

use KaririCode\ORM\Contract\QueryLogger;

/**
 * Emits completed operation names and durations in milliseconds. A repeated
 * parameterized SELECT is a development hint, never proof of an N+1.
 *
 * Preconditions: without an exporter telemetry is disabled. Zero disables
 * repeat detection.
 * Thread-safety: scope to the worker request and reset at its boundary.
 * Side effects: calls the exporter without SQL text or parameters.
 * Example: `new OrmTelemetry($record, repeatThreshold: 5)`
 * References: SPEC-001 §6.1, OpenTelemetry database client conventions.
 *
 * @api
 */
final class OrmTelemetry implements QueryLogger
{
    /** @var array<string, int> */
    private array $counts = [];

    /** @param (\Closure(string, float): void)|null $record */
    public function __construct(
        private readonly ?\Closure $record = null,
        private readonly int $repeatThreshold = 0,
    ) {}

    public function isEnabled(): bool
    {
        return $this->record !== null;
    }

    #[\Override]
    public function log(string $sql, array $bindings, float $durationMs): void
    {
        $this->record('db.query', $durationMs);
        if ($this->repeatThreshold < 2 || $bindings === [] || !str_starts_with(strtoupper(ltrim($sql)), 'SELECT ')) {
            return;
        }
        $key = hash('xxh3', $sql);
        if (!isset($this->counts[$key]) && count($this->counts) >= 256) {
            return;
        }
        $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
        if ($this->counts[$key] === $this->repeatThreshold) {
            $this->record('orm.possible_n_plus_one', $durationMs);
        }
    }

    public function record(string $operation, float $durationMs): void
    {
        if ($this->record === null) {
            return;
        }

        try {
            ($this->record)($operation, $durationMs);
        } catch (\Throwable) {
            // An exporter must never turn a committed transaction into a failed write.
        }
    }

    public function reset(): void
    {
        $this->counts = [];
    }
}
