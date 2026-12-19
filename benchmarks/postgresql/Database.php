<?php

declare(strict_types=1);

namespace OrmBench\Pg;

final class Database
{
    public const int TENANT_STRIDE = 1_000_000;
    public const int REQUEST_STRIDE = 100_000_000;
    public const int INITIAL_STOCK = 100;

    public static function env(string $name, ?string $default = null): string
    {
        $value = getenv($name);
        if ($value === false && $default === null) {
            throw new \RuntimeException("Set {$name} for the disposable benchmark database.");
        }

        return $value === false ? (string) $default : $value;
    }

    public static function dbName(): string
    {
        $db = self::env('ORM_BENCH_DB', 'orm_bench');
        if (!preg_match('/\Aorm_bench[a-z0-9_]*\z/', $db)) {
            throw new \InvalidArgumentException('Use a dedicated database named orm_bench or orm_bench_*.');
        }

        return $db;
    }

    public static function pdo(bool $owner = false): \PDO
    {
        $host = self::env('ORM_BENCH_HOST', '127.0.0.1');
        $port = self::env('ORM_BENCH_PORT', '5432');
        if (preg_match('/\A[a-z0-9.:-]+\z/i', $host) !== 1 || !ctype_digit($port)) {
            throw new \InvalidArgumentException('Invalid PostgreSQL host or port.');
        }
        $role = $owner ? 'OWNER' : 'APP';
        $dsn = "pgsql:host={$host};port={$port};dbname=" . self::dbName();
        $pdo = new \PDO($dsn, self::env("ORM_BENCH_{$role}_USER"), self::env("ORM_BENCH_{$role}_PASSWORD", ''), [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        if ($owner) {
            self::configure($pdo);
        } else {
            self::configureApp($pdo);
        }

        return $pdo;
    }

    private static function configure(\PDO $pdo): void
    {
        $pdo->exec("SET TIME ZONE 'UTC'");
        $pdo->exec("SET statement_timeout = '5s'");
        $pdo->exec("SET lock_timeout = '3s'");
    }

    public static function configureApp(\PDO $pdo): void
    {
        self::configure($pdo);
        if ($pdo->query('SELECT 1 FROM pg_roles WHERE rolname = current_user AND (rolsuper OR rolbypassrls)')->fetchColumn() !== false) {
            throw new \RuntimeException('The app role must not be superuser or BYPASSRLS.');
        }

    }

    public static function scope(\PDO $pdo, string $schema): void
    {
        if (preg_match('/\Aob_[a-f0-9]{16}\z/', $schema) !== 1) {
            throw new \InvalidArgumentException('Invalid benchmark schema.');
        }

        $pdo->exec("SET search_path TO {$schema}, pg_catalog");
    }

    public static function seed(\PDO $owner, string $schema, int $rows): void
    {
        self::scope($owner, $schema);
        $role = self::env('ORM_BENCH_APP_USER');
        if (preg_match('/\A[a-z_][a-z0-9_]*\z/', $role) !== 1 || $owner->query('SELECT current_user')->fetchColumn() === $role) {
            throw new \InvalidArgumentException('Use a distinct lower-case app role, not the schema owner.');
        }

        $owner->beginTransaction();
        try {
            $owner->exec("CREATE SCHEMA {$schema}");
            $owner->exec("GRANT USAGE ON SCHEMA {$schema} TO \"{$role}\"");
            $owner->exec(<<<'SQL'
                CREATE TABLE stock (
                    id integer PRIMARY KEY, tenant_id integer NOT NULL,
                    available integer NOT NULL CHECK (available >= 0),
                    UNIQUE (tenant_id, id)
                );
                CREATE INDEX stock_tenant_cursor ON stock (tenant_id, id);
                CREATE TABLE reservations (
                    id integer PRIMARY KEY, tenant_id integer NOT NULL,
                    stock_id integer NOT NULL, quantity integer NOT NULL CHECK (quantity > 0),
                    UNIQUE (tenant_id, id),
                    FOREIGN KEY (tenant_id, stock_id) REFERENCES stock (tenant_id, id)
                );
                CREATE TABLE outbox (
                    id integer PRIMARY KEY, tenant_id integer NOT NULL, quantity integer NOT NULL,
                    FOREIGN KEY (tenant_id, id) REFERENCES reservations (tenant_id, id)
                );
                SQL);
            $insert = $owner->prepare('INSERT INTO stock SELECT t * 1000000 + g, t, 100 FROM generate_series(1,2) AS t CROSS JOIN generate_series(1,CAST(? AS int)) AS g');
            $insert->execute([$rows]);

            foreach (['stock', 'reservations', 'outbox'] as $table) {
                $owner->exec("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
                $owner->exec("CREATE POLICY tenant ON {$table} USING (tenant_id = NULLIF(current_setting('kcbench.tenant', true), '')::integer)");
                $owner->exec("GRANT SELECT, INSERT, UPDATE ON {$table} TO \"{$role}\"");
            }
            $owner->exec('ANALYZE stock');
            $owner->commit();
        } catch (\Throwable $error) {
            $owner->rollBack();
            throw $error;
        }
    }
}
