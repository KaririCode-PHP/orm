<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Support;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Contract\Connection\TenantStrategy;
use KaririCode\ORM\Contract\QueryLogger;
use PHPUnit\Framework\TestCase;

// ── Databases ────────────────────────────────────────────────────────

/**
 * Real-database connections for integration tests. PostgreSQL and MySQL are
 * opt-in through environment variables (CI sets them); tests are skipped
 * when a server is not configured.
 *
 *   ORM_TEST_PGSQL_DSN, ORM_TEST_PGSQL_USER, ORM_TEST_PGSQL_PASSWORD   (schema owner)
 *   ORM_TEST_PGSQL_APP_USER, ORM_TEST_PGSQL_APP_PASSWORD               (non-owner, RLS applies)
 *   ORM_TEST_MYSQL_DSN, ORM_TEST_MYSQL_USER, ORM_TEST_MYSQL_PASSWORD
 */
final class Databases
{
    public static function sqlite(?QueryLogger $logger = null): Connection
    {
        return new Connection(new ConnectionConfig('sqlite::memory:', '', ''), queryLogger: $logger);
    }

    public static function pgsql(TestCase $test, ?QueryLogger $logger = null, bool $asApp = false): Connection
    {
        $dsn = self::env($test, 'ORM_TEST_PGSQL_DSN');
        $user = $asApp ? self::env($test, 'ORM_TEST_PGSQL_APP_USER') : self::env($test, 'ORM_TEST_PGSQL_USER');
        $pass = $asApp ? self::env($test, 'ORM_TEST_PGSQL_APP_PASSWORD') : self::env($test, 'ORM_TEST_PGSQL_PASSWORD');

        return new Connection(new ConnectionConfig($dsn, $user, $pass), queryLogger: $logger);
    }

    public static function mysql(TestCase $test, ?QueryLogger $logger = null, ?TenantStrategy $strategy = null): Connection
    {
        return new Connection(
            new ConnectionConfig(
                self::env($test, 'ORM_TEST_MYSQL_DSN'),
                self::env($test, 'ORM_TEST_MYSQL_USER'),
                self::env($test, 'ORM_TEST_MYSQL_PASSWORD'),
            ),
            $strategy,
            $logger,
        );
    }

    private static function env(TestCase $test, string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            $test::markTestSkipped("{$name} is not set — real-database test skipped.");
        }

        return $value;
    }
}
