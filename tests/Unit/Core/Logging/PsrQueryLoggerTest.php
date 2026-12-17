<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Logging;

use KaririCode\ORM\Core\Logging\PsrQueryLogger;
use KaririCode\ORM\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

// ── PsrQueryLoggerTest ───────────────────────────────────────────────

/** Statements as PSR-3 records, without the binding values (ADR-020, E-047). */
final class PsrQueryLoggerTest extends TestCase
{
    public function testAStatementIsADebugRecordWithoutItsValues(): void
    {
        $logger = new RecordingLogger();

        (new PsrQueryLogger($logger))->log('SELECT * FROM users WHERE email = :email', ['email' => 'ana@example.org'], 1.23456);

        self::assertSame([[
            'level'   => LogLevel::DEBUG,
            'message' => 'SQL statement',
            'context' => ['sql' => 'SELECT * FROM users WHERE email = :email', 'duration_ms' => 1.235, 'bindings' => 1],
        ]], $logger->records);
    }

    public function testAStatementAtTheThresholdIsAWarning(): void
    {
        $logger = new RecordingLogger();
        $queries = new PsrQueryLogger($logger, slowQueryMs: 200.0);

        $queries->log('SELECT 1', [], 199.9);
        $queries->log('SELECT 2', [], 200.0);

        self::assertSame([LogLevel::DEBUG, LogLevel::WARNING], array_column($logger->records, 'level'));
        self::assertSame('Slow SQL statement', $logger->records[1]['message']);
    }
}
