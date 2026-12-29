<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── ConnectionException ──────────────────────────────────────────────

/**
 * Connection could not open a usable PDO handle: at construction, when it
 * reconnects before a retry, or when its factory returns no PDO or one
 * inside a transaction.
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
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Exception\ConnectionException;
 *
 * try {
 *     new Connection(new ConnectionConfig('sqlite:/no/such/directory/shop.db', '', ''));
 * } catch (ConnectionException $refused) {
 * }
 * assert(isset($refused));
 * assert(str_starts_with($refused->dsn, 'sqlite:'));
 * ```
 *
 * References: Spec V4.3.3 §8.4, E-047; SPEC-001 §13.
 *
 * @api
 */
final class ConnectionException extends RuntimeBase implements OrmException
{
    /** The DSN, credentials removed. */
    public private(set) string $dsn = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::ConnectionFailed, message: $message, previous: $previous);
    }

    public static function connectionFailed(string $dsn, ?\Throwable $previous = null): self
    {
        $redacted = self::redact($dsn);
        $failure  = new self(message: "Cannot connect to '{$redacted}'.", previous: $previous);
        $failure->dsn = $redacted;

        return $failure;
    }

    public static function invalidNativeHandle(): self
    {
        return new self(message: 'The connection factory returned no PDO, or a PDO inside a transaction.');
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
