<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection;

use KaririCode\ORM\Core\Connection\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The three fetch paths preserve the native associative row on each supported driver. */
final class NativeFetchShapeTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function engines(): iterable
    {
        yield 'SQLite' => ['sqlite'];
        yield 'PostgreSQL' => ['pgsql'];
        yield 'MySQL or MariaDB' => ['mysql'];
    }

    #[Test]
    #[DataProvider('engines')]
    public function preservesKeyOrderAndNativeValues(string $engine): void
    {
        $pdo = $this->pdo($engine);
        $connection = new Connection(static fn(): \PDO => $pdo);
        $numeric = $engine === 'mysql' ? '`0`' : '"0"';
        $mixedCase = $engine === 'mysql' ? '`MixedCase`' : '"MixedCase"';
        $sql = "SELECT 5 AS {$numeric}, NULL AS missing, 12 AS repeated, 13 AS repeated, 'value' AS {$mixedCase}";
        $expected = $pdo->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $expected);
        $native = $expected->fetchAll(\PDO::FETCH_ASSOC);

        self::assertCount(1, $native);
        $row = $native[0];
        self::assertIsArray($row);
        self::assertSame([0, 'missing', 'repeated', 'MixedCase'], array_keys($row));
        self::assertNull($row['missing']);
        self::assertSame($native, $connection->fetchAll($sql));
        self::assertSame($native[0], $connection->fetchOne($sql));
        self::assertSame($native, iterator_to_array($connection->fetchGenerator($sql), false));

        $empty = $sql . ' WHERE 1 = 0';
        self::assertSame([], $connection->fetchAll($empty));
        self::assertNull($connection->fetchOne($empty));
        self::assertSame([], iterator_to_array($connection->fetchGenerator($empty), false));
    }

    private function pdo(string $engine): \PDO
    {
        if ($engine === 'sqlite') {
            return new \PDO('sqlite::memory:');
        }

        $prefix = 'ORM_TEST_' . strtoupper($engine) . '_';
        $dsn = getenv($prefix . 'DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped("{$prefix}DSN is not set.");
        }

        return new \PDO($dsn, (string) getenv($prefix . 'USER'), (string) getenv($prefix . 'PASSWORD'));
    }
}
