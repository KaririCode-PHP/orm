<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\CommitFailedException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PostgreSQL gives up a transaction at its first failure and answers its
 * COMMIT as if it had committed (ORM_TEST_PGSQL_*; ADR-026).
 */
final class PostgreSqlAbortedTransactionTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = Databases::pgsql($this);
        $this->db->execute('CREATE TEMPORARY TABLE wt_audit (id INTEGER PRIMARY KEY)');
    }

    #[Test]
    public function aCommitThatWouldRollBackIsRefused(): void
    {
        $ran = false;
        $this->db->beginTransaction();
        $this->db->afterCommit(static function () use (&$ran): void {
            $ran = true;
        });
        $this->db->execute('INSERT INTO wt_audit VALUES (1)');
        $duplicate = $this->failureOf('INSERT INTO wt_audit VALUES (1)');

        try {
            $this->db->commit();
            self::fail('PostgreSQL rolled it back');
        } catch (CommitFailedException $refused) {
            self::assertSame(['23505', $duplicate], [$duplicate->sqlState, $refused->getPrevious()]);
        }

        self::assertFalse($ran, 'nobody hears of a commit that did not happen');
        self::assertSame([], $this->db->fetchAll('SELECT id FROM wt_audit'));
    }

    #[Test]
    public function aSavepointAndAnErrorOfPdoItselfLeaveItUsable(): void
    {
        $this->db->beginTransaction();
        $this->db->execute('INSERT INTO wt_audit VALUES (1)');
        $this->db->beginTransaction();
        $this->failureOf('INSERT INTO wt_audit VALUES (1)');
        self::assertSame('25P02', $this->failureOf('INSERT INTO wt_audit VALUES (2)')->sqlState);
        $this->db->rollBack();
        self::assertSame('HY093', $this->failureOf('INSERT INTO wt_audit VALUES (2)', ['unknown' => 2])->sqlState);
        $this->db->execute('INSERT INTO wt_audit VALUES (3)');
        $this->db->commit();

        self::assertSame([1, 3], array_column($this->db->fetchAll('SELECT id FROM wt_audit ORDER BY id'), 'id'));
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
