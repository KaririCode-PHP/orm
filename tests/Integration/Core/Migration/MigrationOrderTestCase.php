<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Migration;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Core\Migration\MigrationRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── MigrationOrderTestCase ───────────────────────────────────────────

/**
 * A rollback reverts the migration that was applied last, whatever its
 * version: one from a branch that is merged late has a lower version than
 * others that are applied, and these ran without it. Each engine tells the
 * order in its own way (SPEC-001 §10.3), so the same cases run on each.
 */
abstract class MigrationOrderTestCase extends TestCase
{
    private const array VERSIONS = ['29990201_000000_000001', '29990201_000000_000002', '29990201_000000_000003', '29990201_000000_000004'];

    private MigrationRepository $history;

    private MigrationExecutor $executor;

    /** @var \ArrayObject<int, string> the up() and the down() that ran, in order */
    private \ArrayObject $ran;

    /** @var array<string, MigrationFixture> by version */
    private array $migrations = [];

    abstract protected function connection(): Connection;

    protected function setUp(): void
    {
        $connection     = $this->connection();
        $this->history  = new MigrationRepository($connection);
        $this->executor = new MigrationExecutor($connection, $this->history);
        $this->ran      = new \ArrayObject();

        foreach (self::VERSIONS as $version) {
            $this->migrations[$version] = new MigrationFixture($version, $this->ran);
        }
        $this->history->ensureTable();
    }

    /** The history of a server outlives the test: a case that failed halfway leaves no version behind. */
    protected function tearDown(): void
    {
        foreach ($this->migrations as $migration) {
            $this->history->markReverted($migration);
        }
    }

    #[Test]
    public function aRollbackRevertsTheMigrationThatWasAppliedLast(): void
    {
        foreach (self::ordersOf(self::VERSIONS) as $arrival) {
            $known = [];
            foreach ($arrival as $version) {
                $known[] = $this->migrations[$version];
                self::assertSame([$version], $this->executor->migrate($known), 'only the one that arrived is applied: ' . implode(', ', $arrival));
            }
            foreach (array_reverse($arrival) as $version) {
                self::assertSame($version, $this->history->lastApplied(), implode(', ', $arrival));
                self::assertSame($version, $this->executor->rollback($known), implode(', ', $arrival));
            }

            self::assertSame(
                [...array_map(static fn(string $version): string => "up {$version}", $arrival), ...array_map(static fn(string $version): string => "down {$version}", array_reverse($arrival))],
                $this->ran->exchangeArray([]),
            );
        }
    }

    #[Test]
    public function theMigrationsOfOneRunAreRevertedFromTheHighestVersionDown(): void
    {
        $given = array_values(array_reverse($this->migrations));

        self::assertSame(self::VERSIONS, $this->executor->migrate($given));
        foreach (array_reverse(self::VERSIONS) as $version) {
            self::assertSame($version, $this->executor->rollback($given));
        }
    }

    /**
     * @param list<string> $versions
     *
     * @return iterable<list<string>> every order in which they can arrive
     */
    private static function ordersOf(array $versions): iterable
    {
        if ($versions === []) {
            yield [];
        }
        foreach ($versions as $first) {
            foreach (self::ordersOf(array_values(array_diff($versions, [$first]))) as $rest) {
                yield [$first, ...$rest];
            }
        }
    }
}
