<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\CommitFailedException;
use KaririCode\ORM\Exception\ConnectionQuarantinedException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What PostgreSQL refuses over a connection that goes on, and what a
 * connection that ended leaves unknown (ORM_TEST_PGSQL_*; ADR-027).
 */
final class PostgreSqlLostConnectionTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = Databases::pgsql($this);
        $this->db->execute('CREATE TEMPORARY TABLE wt_audit (id INTEGER PRIMARY KEY, total INTEGER)');
    }

    /** PostgreSQL answers with SQLSTATE 08P01, of the class of the lost connections. */
    #[Test]
    public function aMissingParameterFailsAlone(): void
    {
        $this->db->beginTransaction();
        $this->db->execute('INSERT INTO wt_audit VALUES (1, 1)');
        $this->db->beginTransaction();
        self::assertSame('08P01', $this->failureOf('INSERT INTO wt_audit VALUES (:id, :total)', ['id' => 2])->sqlState);
        $this->db->rollBack();
        $this->db->execute('INSERT INTO wt_audit VALUES (3, 3)');
        $this->db->commit();
        self::assertSame('08P01', $this->failureOf('INSERT INTO wt_audit VALUES (:id, :total)', ['id' => 4])->sqlState);

        self::assertSame([1, 3], array_column($this->db->fetchAll('SELECT id FROM wt_audit ORDER BY id'), 'id'), 'the table is of this connection');
    }

    #[Test]
    public function theResultOfAStatementWhoseConnectionEndedIsUnknown(): void
    {
        $this->endTheConnection();
        self::assertSame('08007', $this->failureOf('INSERT INTO wt_audit VALUES (1, 1)')->sqlState);

        $this->expectException(ConnectionQuarantinedException::class);
        $this->db->fetchAll('SELECT id FROM wt_audit');
    }

    #[Test]
    public function theOutcomeOfACommitWhoseConnectionEndedIsUnknown(): void
    {
        $this->db->beginTransaction();
        $this->db->execute('INSERT INTO wt_audit VALUES (1, 1)');
        $this->endTheConnection();

        try {
            $this->db->commit();
            self::fail('nobody confirmed it');
        } catch (CommitFailedException $failure) {
            self::assertTrue($failure->outcomeUnknown);
        }

        self::assertFalse($this->db->ping());
    }

    private function endTheConnection(): void
    {
        $backend = $this->db->fetchOne('SELECT pg_backend_pid() AS pid');
        self::assertIsArray($backend);
        self::assertSame([['ended' => true]], Databases::pgsql($this)->fetchAll('SELECT pg_terminate_backend(:pid, 60000) AS ended', $backend));
    }

    /** @param array<string, int> $bindings */
    private function failureOf(string $statement, array $bindings = []): QueryException
    {
        try {
            $this->db->execute($statement, $bindings);
        } catch (QueryException $failure) {
            return $failure;
        }

        self::fail($statement);
    }
}
