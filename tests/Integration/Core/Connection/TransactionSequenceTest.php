<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

// ── TransactionSequenceTest ──────────────────────────────────────────

/**
 * Random sequences of begin, write, commit and rollback, up to five levels
 * deep. What a level wrote is there until a rollback of that level or of one
 * around it, and its callbacks run with the outermost commit, in the order in
 * which they were given. AfterCommitTest has the examples.
 */
#[CoversClass(Connection::class)]
final class TransactionSequenceTest extends TestCase
{
    private const int STEPS = 300;

    private Connection $connection;

    /** @var list<int> what the callbacks saw */
    private array $ran = [];

    /** @var list<int> what an outermost commit kept */
    private array $kept = [];

    /** @var list<list<int>> what each open level wrote */
    private array $levels = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        $this->connection->execute('CREATE TABLE steps (id INTEGER PRIMARY KEY)');
    }

    #[Test]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    public function whatALevelDidLastsAsLongAsTheLevelsAroundIt(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        for ($step = 1; $step <= self::STEPS; ++$step) {
            $way = $this->levels === [] ? 'begin' : ['begin', 'write', 'write', 'write', 'commit', 'roll back'][$random->getInt(count($this->levels) < 5 ? 0 : 1, 5)];
            match ($way) {
                'begin'     => $this->begin(),
                'write'     => $this->write($step),
                'commit'    => $this->commit(),
                'roll back' => $this->rollBack(),
            };

            $said = "seed {$seed}, step {$step}: {$way}, now at level " . count($this->levels);
            self::assertSame($this->levels !== [], $this->connection->inTransaction(), $said);
            self::assertSame($this->kept, $this->ran, $said);
            self::assertSame(array_merge($this->kept, ...$this->levels), array_column($this->connection->fetchAll('SELECT id FROM steps ORDER BY id'), 'id'), $said);
        }
        self::assertNotSame([], $this->kept);
    }

    private function begin(): void
    {
        $this->connection->beginTransaction();
        $this->levels[] = [];
    }

    private function write(int $step): void
    {
        $this->connection->execute('INSERT INTO steps VALUES (:id)', ['id' => $step]);
        $this->connection->afterCommit(function () use ($step): void {
            $this->ran[] = $step;
        });
        $this->levels[] = [...array_pop($this->levels) ?? [], $step];
    }

    private function commit(): void
    {
        $this->connection->commit();
        $done = array_pop($this->levels) ?? [];
        if ($this->levels === []) {
            $this->kept = [...$this->kept, ...$done];
        } else {
            $this->levels[] = [...array_pop($this->levels), ...$done];
        }
    }

    private function rollBack(): void
    {
        $this->connection->rollBack();
        array_pop($this->levels);
    }
}
