<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Runtime;

// ── ConnectionException (9300–9349) ──────────────────────────────────

final class ConnectionException extends \RuntimeException implements OrmException, Runtime
{
    public static function connectionFailed(string $dsn, string $error, ?\Throwable $prev = null): self
    {
        return new self('Cannot connect to \'' . self::redact($dsn) . "': {$error}", 5281, $prev);
    }

    /**
     * Removes credentials a DSN may carry (pgsql "password=…", "user=…",
     * URL-style "user:pass@") so they never reach logs or error trackers.
     */
    private static function redact(string $dsn): string
    {
        $dsn = (string) preg_replace('/\b(password|pwd|user|username)=[^;]*/i', '$1=***', $dsn);

        return (string) preg_replace('#//[^/@]*@#', '//***@', $dsn);
    }
}
