<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Connection;

// ── ConnectionConfig ─────────────────────────────────────────────────

/**
 * Parameters of one PDO connection: DSN, credentials and connect timeout.
 *
 * The password is a #[\SensitiveParameter], so stack traces redact it, and
 * __debugInfo() masks it in var_dump() and print_r(). Pooling is out of
 * scope: one Connection holds one handle; use PgBouncer or pgpool-II.
 *
 * Preconditions: the password stays a public property: var_export(),
 * json_encode() and direct reads show it, so keep instances out of logs.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 *
 * $config = new ConnectionConfig(
 *     dsn: 'pgsql:host=db;port=5432;dbname=shop',
 *     username: 'shop',
 *     password: getenv('DB_PASSWORD') ?: '',
 *     connectTimeoutSeconds: 3,
 * );
 *
 * assert($config->connectTimeoutSeconds === 3);   // nothing connects until a Connection is built
 * ```
 *
 * References: SPEC-001 §6.1; Spec V4.3.3 E-047.
 *
 * @api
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
