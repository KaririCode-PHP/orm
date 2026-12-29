<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Core\Connection\Strategy\MySqlTenantStrategy;
use KaririCode\ORM\Exception\MissingTenantContextException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Exception\RetryNotAllowedException;
use KaririCode\ORM\Exception\TenantBoundaryException;
use KaririCode\ORM\Core\Tenancy\TenantBreach;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedNoteFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\NoteFixture;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── SessionTest ──────────────────────────────────────────────────────

/** The scopes a session opens around the work of its caller: one tenant, one transaction with its retries. */
final class SessionTest extends TestCase
{
    private Connection $connection;
    private Session $session;

    protected function setUp(): void
    {
        $this->connection = new Connection(new ConnectionConfig('sqlite::memory:', '', ''), tenantStrategy: new MySqlTenantStrategy());
        $this->connection->execute('CREATE TABLE wt_notes (id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, body TEXT NOT NULL)');
        $this->connection->execute("INSERT INTO wt_notes VALUES ('n1', 'acme', 'of acme'), ('n2', 'globex', 'of globex')");
        $this->session = SessionFactory::create($this->connection);
    }

    // ── forTenant ────────────────────────────────────────────────────────

    #[Test]
    public function theWorkOfATenantSeesItsRowsAndLeavesNothingBehind(): void
    {
        $bodies = [];
        foreach (['acme', 'globex'] as $tenant) {
            $bodies[] = $this->session->forTenant(static fn(): string => $tenant, function (Session $session) use ($tenant): array {
                self::assertSame($tenant, $session->tenantContext->current());

                return array_map(static fn(ScopedNoteFixture $note): string => $note->body, $session->getRepository(ScopedNoteFixture::class)->findAll());
            });
        }

        self::assertSame([['of acme'], ['of globex']], $bodies);
        self::assertNull($this->session->tenantContext->current());
    }

    #[Test]
    public function aFailedWorkEndsItsTenantItsTransactionAndItsEntities(): void
    {
        $pending = new ScopedNoteFixture('n3', 'acme', 'never stored');
        try {
            $this->session->forTenant(static fn(): string => 'acme', function (Session $session) use ($pending): never {
                $this->connection->beginTransaction();
                $session->persist($pending);
                $session->flush();
                throw new \DomainException('no');
            });
        } catch (\DomainException) {
        }

        self::assertNull($this->session->tenantContext->current());
        self::assertFalse($this->connection->inTransaction());
        self::assertSame([], $this->session->pendingChanges()['inserts']);
        self::assertCount(2, $this->connection->fetchAll('SELECT id FROM wt_notes'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function anUnknownTenantRunsNoWork(): void
    {
        try {
            $this->session->forTenant(static fn(): null => null, $this->deleteNotes(...));
            self::fail('Work ran without a tenant.');
        } catch (MissingTenantContextException) {
            self::assertCount(2, $this->connection->fetchAll('SELECT id FROM wt_notes'));
        }
    }

    #[Test]
    #[Group('fail-closed')]
    #[TestWith(['tenant'])]
    #[TestWith(['transaction'])]
    #[TestWith(['work'])]
    public function theWorkOfATenantDoesNotStartInsideAnother(string $open): void
    {
        match ($open) {
            'tenant'      => $this->session->setTenant('acme'),
            'transaction' => $this->connection->beginTransaction(),
            default       => $this->session->persist(new NoteFixture(1, 'pending')),
        };

        try {
            $this->session->forTenant(static fn(): string => 'globex', $this->deleteNotes(...));
            self::fail('A tenant scope opened inside other work.');
        } catch (TenantBoundaryException $refused) {
            self::assertSame(TenantBreach::ScopeNotFresh, $refused->breach);
        }
        self::assertCount(2, $this->connection->fetchAll('SELECT id FROM wt_notes'));
        self::assertSame($open === 'tenant' ? 'acme' : null, $this->session->tenantContext->current());
        self::assertSame($open === 'transaction', $this->connection->inTransaction());
        self::assertCount($open === 'work' ? 1 : 0, $this->session->pendingChanges()['inserts']);
    }

    #[Test]
    #[Group('fail-closed')]
    public function theTenantDoesNotChangeInsideATransaction(): void
    {
        $this->session->setTenant('acme');
        $this->connection->beginTransaction();
        $this->session->setTenant('acme');

        try {
            $this->session->setTenant('globex');
            self::fail('The tenant changed inside a transaction.');
        } catch (TenantBoundaryException $refused) {
            self::assertSame(TenantBreach::SwitchInTransaction, $refused->breach);
        }
        self::assertSame('acme', $this->session->tenantContext->current());
    }

    // ── retryTransaction ─────────────────────────────────────────────────

    #[Test]
    public function onlyAConflictBetweenTransactionsIsReplayed(): void
    {
        $runs = 0;
        $done = $this->session->retryTransaction(function () use (&$runs): string {
            $this->connection->execute("INSERT INTO wt_notes VALUES ('r', 'acme', 'once')");
            if (++$runs < 3) {
                throw self::failure('40001');
            }

            return 'done';
        });
        self::assertSame(['done', 3], [$done, $runs]);
        self::assertCount(3, $this->connection->fetchAll('SELECT id FROM wt_notes'));

        $runs    = 0;
        $refused = self::failure('23505');
        self::assertSame($refused, $this->failureOf(static function () use (&$runs, $refused): never {
            ++$runs;
            throw $refused;
        }));
        self::assertSame(1, $runs);
    }

    #[Test]
    public function theLastConflictSurfacesAfterTheGivenAttempts(): void
    {
        $runs     = 0;
        $conflict = self::failure('40P01');

        self::assertSame($conflict, $this->failureOf(static function () use (&$runs, $conflict): never {
            ++$runs;
            throw $conflict;
        }, attempts: 2));
        self::assertSame(2, $runs);
        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    public function aReplayNeedsTheWholeTransactionForItself(): void
    {
        $this->connection->beginTransaction();
        self::assertInstanceOf(RetryNotAllowedException::class, $this->failureOf($this->deleteNotes(...)));
        $this->connection->rollBack();

        $this->session->persist(new NoteFixture(1, 'pending'));
        self::assertInstanceOf(RetryNotAllowedException::class, $this->failureOf($this->deleteNotes(...)));
        $this->session->clear();

        foreach ([0, 11] as $attempts) {
            self::assertInstanceOf(RetryNotAllowedException::class, $this->failureOf($this->deleteNotes(...), $attempts));
        }
        self::assertCount(2, $this->connection->fetchAll('SELECT id FROM wt_notes'));
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function deleteNotes(): int
    {
        return $this->connection->execute('DELETE FROM wt_notes');
    }

    /**
     * @param callable(Session): mixed $work
     * @phpstan-impure
     */
    private function failureOf(callable $work, int $attempts = 3): ?\Throwable
    {
        try {
            $this->session->retryTransaction($work, $attempts);

            return null;
        } catch (\Throwable $failure) {
            return $failure;
        }
    }

    private static function failure(string $sqlState): QueryException
    {
        return QueryException::executionFailed('UPDATE wt_notes SET body = body', $sqlState);
    }
}
