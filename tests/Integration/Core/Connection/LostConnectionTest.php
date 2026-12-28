<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Tests\Integration\Core\Connection\Fixture\PostgreSqlLikePdo;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * On PostgreSQL libpq says whether the connection was lost, whatever the
 * failure says (ADR-027). PostgreSqlLostConnectionTest asks the server.
 */
final class LostConnectionTest extends TestCase
{
    /** libpq says it with "SSL SYSCALL error: EOF detected", or in the language of the process. */
    #[Test]
    #[Group('fail-closed')]
    public function aLossThatNoTextNamesLeavesTheResultUnknown(): void
    {
        $pdo = new PostgreSqlLikePdo();
        $db  = $this->connect($pdo);

        $pdo->isLost = true;

        self::assertSame('08007', self::failureOf(static fn(): int => $db->execute('INSERT INTO invoices VALUES (1)'))->sqlState);
        self::assertFalse($db->ping(), 'the connection is quarantined');
    }

    /** A statement over a foreign table fails so when the other server is away. */
    #[Test]
    #[Group('fail-closed')]
    public function theLostConnectionOfAnotherServerFailsTheStatementAlone(): void
    {
        $db = $this->connect(new PostgreSqlLikePdo());
        $db->execute('CREATE TRIGGER archive BEFORE INSERT ON invoices BEGIN SELECT RAISE(ABORT, \'could not connect to server "archive"\'); END');

        self::assertSame('23000', self::failureOf(static fn(): int => $db->execute('INSERT INTO invoices VALUES (2)'))->sqlState);
        self::assertSame([['id' => 1]], $db->fetchAll('SELECT id FROM invoices'));
    }

    private function connect(\PDO $pdo): Connection
    {
        $db = new Connection(static fn(): \PDO => $pdo);
        $db->execute('CREATE TABLE invoices (id INTEGER PRIMARY KEY)');
        $db->execute('INSERT INTO invoices VALUES (1)');

        return $db;
    }

    /** @param \Closure(): mixed $statement */
    private static function failureOf(\Closure $statement): QueryException
    {
        try {
            $statement();
        } catch (QueryException $failure) {
            return $failure;
        }

        self::fail('The statement was accepted.');
    }
}
