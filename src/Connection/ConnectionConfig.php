<?php

declare(strict_types=1);

namespace KaririCode\ORM\Connection;

// ── ConnectionConfig ─────────────────────────────────────────────────

/**
 * Immutable connection parameters for a single PDO connection.
 *
 * DSN format: pgsql:host=localhost;port=5432;dbname=kariricode
 *
 * Connection pooling is out of scope for V4.x — the Connection class manages
 * a single PDO handle. External pooling (PgBouncer, pgpool-II) is the
 * recommended strategy for production workloads.
 *
 * The password is marked #[\SensitiveParameter] so PHP redacts it from stack
 * traces, and __debugInfo() hides it from var_dump()/print_r() output.
 */
final readonly class ConnectionConfig
{
    public function __construct(
        public string $dsn,
        public string $username,
        #[\SensitiveParameter]
        public string $password,
        public int    $connectTimeoutSeconds = 5,
    ) {}

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'dsn'                   => $this->dsn,
            'username'              => $this->username,
            'password'              => '***',
            'connectTimeoutSeconds' => $this->connectTimeoutSeconds,
        ];
    }
}
