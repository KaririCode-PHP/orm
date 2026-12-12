<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── ConnectionException ──────────────────────────────────────────────

/**
 * Connection could not open its PDO handle: at construction, or when it
 * reconnects before a retry.
 *
 * Family Runtime; code 5281.
 *
 * Preconditions: the message carries the DSN with user, password and URL
 * credentials redacted, and the driver's error text, which can name the host
 * or the user.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `new Connection(new ConnectionConfig('pgsql:host=down', 'u', 'p'))`
 * throws connectionFailed().
 *
 * References: Spec V4.3.3 §8.4, E-047; SPEC-001 §13.
 *
 * @api
 */
final class ConnectionException extends RuntimeBase implements OrmException
{
    public static function connectionFailed(string $dsn, string $error, ?\Throwable $prev = null): self
    {
        return new self(errorCode: OrmCode::ConnectionFailed, message: 'Cannot connect to \'' . self::redact($dsn) . "': {$error}", previous: $prev);
    }

    /**
     * Removes credentials a DSN may carry (pgsql "password=…", "user=…",
     * URL-style "user:pass@") so they never reach logs or error trackers.
     */
    private static function redact(string $dsn): string
    {
        $dsn = (string) preg_replace(pattern: '/\b(password|pwd|user|username)=[^;]*/i', replacement: '$1=***', subject: $dsn);

        return (string) preg_replace(pattern: '#//[^/@]*@#', replacement: '//***@', subject: $dsn);
    }
}
