<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Schema\Dialect;

use KaririCode\ORM\Contract\Schema\Dialect;

// ── DialectResolver ──────────────────────────────────────────────────

/**
 * Picks the Dialect of a PDO driver, so a component that holds only a
 * connection speaks its database's SQL.
 *
 * 'mysql' (MySQL and MariaDB) gives MySqlDialect, 'sqlite' SqliteDialect,
 * and any other driver PostgreSqlDialect, the database the ORM was written
 * for.
 *
 * Preconditions: none; a component that takes a Dialect uses the one it is
 * given and asks this only when it was given none.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example: `DialectResolver::forDriver($connection->driverName())->upsertIgnoreClause('event_id')`
 *
 * References: SPEC-001 §10.1, §12.
 *
 * @internal
 */
final class DialectResolver
{
    public static function forDriver(string $driverName): Dialect
    {
        return match ($driverName) {
            'mysql'  => new MySqlDialect(),
            'sqlite' => new SqliteDialect(),
            default  => new PostgreSqlDialect(),
        };
    }
}
