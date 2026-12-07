<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Support;

use Psr\Log\AbstractLogger;

// ── RecordingLogger ──────────────────────────────────────────────────

/** A PSR-3 logger that keeps every record in memory. */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    public array $records = [];

    /** @param array<mixed> $context */
    #[\Override]
    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}
