<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Exception;

use KaririCode\ORM\Exception\ConnectionException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ConnectionExceptionTest ──────────────────────────────────────────

/**
 * The DSN a connection failure exposes, in its message and in $dsn, keeps
 * its credentials out (E-047).
 */
final class ConnectionExceptionTest extends TestCase
{
    #[Test]
    public function aConnectionFailureKeepsTheCredentialsOutOfItsDsn(): void
    {
        $failure = ConnectionException::connectionFailed('pgsql:host=db;user=app;password=secret');

        self::assertSame('pgsql:host=db;user=***;password=***', $failure->dsn);
        self::assertStringNotContainsString('secret', $failure->getMessage());
    }
}
