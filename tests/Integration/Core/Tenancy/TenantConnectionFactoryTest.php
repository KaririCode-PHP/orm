<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Core\Connection\Strategy\MySqlTenantStrategy;
use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use KaririCode\ORM\Exception\MissingTenantContextException;
use KaririCode\ORM\Exception\RlsActivationFailedException;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedNoteFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\SwitchableTenantStrategy;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── TenantConnectionFactoryTest ──────────────────────────────────────

/** Which tenant a read runs under, and who ends its transaction (ADR-007). */
final class TenantConnectionFactoryTest extends TestCase
{
    private SwitchableTenantStrategy $strategy;
    private Connection $connection;
    private TenantContext $tenant;
    private TenantConnectionFactory $factory;

    protected function setUp(): void
    {
        $this->strategy   = new SwitchableTenantStrategy();
        $this->connection = new Connection(new ConnectionConfig('sqlite::memory:', '', ''), tenantStrategy: $this->strategy);
        $this->connection->execute('CREATE TABLE wt_notes (id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, body TEXT NOT NULL)');
        $this->connection->execute("INSERT INTO wt_notes VALUES ('n1', 'acme', 'one'), ('n2', 'acme', 'two'), ('n3', 'globex', 'three')");
        $this->tenant  = new TenantContext();
        $this->factory = new TenantConnectionFactory($this->connection, $this->tenant);
    }

    #[Test]
    #[Group('fail-closed')]
    public function withoutATenantNoWayToTheConnectionIsOpen(): void
    {
        $ways = [
            fn(): mixed => $this->factory->get(rlsRequired: true),
            fn(): mixed => $this->factory->openStreamTransaction(rlsRequired: true),
            fn(): mixed => $this->factory->withTenantTransaction(rlsRequired: true, operation: self::deleteNotes(...)),
        ];

        foreach ($ways as $way) {
            try {
                $way();
                self::fail('A tenant-scoped read ran without a tenant.');
            } catch (MissingTenantContextException) {
                self::assertFalse($this->connection->inTransaction());
            }
        }
        self::assertSame(3, self::countNotes($this->connection));
        self::assertSame([], $this->strategy->activated);
    }

    #[Test]
    public function aGlobalReadNeedsNoTenantAndActivatesNone(): void
    {
        self::assertSame($this->connection, $this->factory->get());
        self::assertSame($this->connection, $this->factory->openStreamTransaction(rlsRequired: false));
        self::assertFalse($this->connection->inTransaction());
        self::assertSame(3, $this->factory->withTenantTransaction(rlsRequired: false, operation: self::countNotes(...)));
        self::assertSame([], $this->strategy->activated);
    }

    #[Test]
    public function aReadRunsUnderTheTenantOfItsMoment(): void
    {
        $seen = [];
        foreach (['acme', 'globex'] as $id) {
            $this->tenant->clear();
            $this->tenant->set($id);
            $this->factory->withTenantTransaction(rlsRequired: true, operation: function (DatabaseConnection $connection) use (&$seen): void {
                self::assertTrue($connection->inTransaction());
                $seen[] = $this->strategy->activated;
            });
        }

        self::assertSame([['acme'], ['acme', 'globex']], $seen);
        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aTenantThatCannotBeActivatedReadsNothing(): void
    {
        $this->tenant->set('acme');
        $this->strategy->isAvailable = false;
        $ways = [
            fn(): mixed => $this->factory->openStreamTransaction(rlsRequired: true),
            fn(): mixed => $this->factory->withTenantTransaction(rlsRequired: true, operation: self::deleteNotes(...)),
        ];

        foreach ($ways as $way) {
            try {
                $way();
                self::fail('A read ran under a tenant that was not activated.');
            } catch (RlsActivationFailedException) {
                self::assertFalse($this->connection->inTransaction());
            }
        }
        self::assertSame(3, self::countNotes($this->connection));
    }

    #[Test]
    public function anOperationThatFailsUndoesOnlyItsOwnTransaction(): void
    {
        $write = static function (DatabaseConnection $connection): never {
            self::deleteNotes($connection);
            throw new \DomainException('no');
        };

        $this->assertFails(fn(): mixed => $this->factory->withTenantTransaction(rlsRequired: false, operation: $write));
        self::assertSame(3, self::countNotes($this->connection));

        // The caller decides about the transaction it opened
        $this->connection->beginTransaction();
        $this->assertFails(fn(): mixed => $this->factory->withTenantTransaction(rlsRequired: false, operation: $write));
        self::assertTrue($this->connection->inTransaction());
        self::assertSame(0, self::countNotes($this->connection));
        $this->connection->rollBack();
        self::assertSame(3, self::countNotes($this->connection));
    }

    #[Test]
    public function aStreamKeepsItsTransactionUntilItsEnd(): void
    {
        $notes = $this->notesOf('acme');

        $bodies = [];
        foreach ($notes->stream() as $note) {
            self::assertTrue($this->connection->inTransaction());
            $bodies[] = $note->body;
        }

        self::assertSame(['one', 'two'], $bodies);
        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    public function aStreamThatIsLeftEarlyEndsItsTransaction(): void
    {
        $notes = $this->notesOf('acme');

        $stream = $notes->stream();
        self::assertSame('one', $stream->current()?->body);
        self::assertTrue($this->connection->inTransaction());
        unset($stream);

        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    public function aStreamInsideATransactionLeavesItOpen(): void
    {
        $notes = $this->notesOf('acme');
        $this->connection->beginTransaction();
        $this->connection->execute("UPDATE wt_notes SET body = 'changed' WHERE id = 'n1'");

        $stream = $notes->stream();
        self::assertSame('changed', $stream->current()?->body);
        unset($stream);

        self::assertTrue($this->connection->inTransaction());
        $this->connection->commit();
        self::assertSame(['body' => 'changed'], $this->connection->fetchOne("SELECT body FROM wt_notes WHERE id = 'n1'"));
    }

    #[Test]
    public function thePredicateIsTheOneOfTheStrategyForTheActiveTenant(): void
    {
        $where = new Connection(new ConnectionConfig('sqlite::memory:', '', ''), tenantStrategy: new MySqlTenantStrategy());
        self::assertNull((new TenantConnectionFactory($where, $this->tenant))->tenantWhereFragment());

        $this->tenant->set("acme' OR 1=1");
        $fragment = (new TenantConnectionFactory($where, $this->tenant))->tenantWhereFragment('account_id');
        self::assertNotNull($fragment);
        self::assertSame('account_id = :__tenant_id', $fragment->sql);
        self::assertSame(['__tenant_id' => "acme' OR 1=1"], $fragment->bindings);
        self::assertNull((new TenantConnectionFactory(Databases::sqlite(), $this->tenant))->tenantWhereFragment());
    }

    /** @return AbstractRepository<ScopedNoteFixture> */
    private function notesOf(string $tenant): AbstractRepository
    {
        $session = SessionFactory::create($this->connection);
        $session->setTenant($tenant);
        $notes = $session->getRepository(ScopedNoteFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $notes);

        return $notes;
    }

    private static function deleteNotes(DatabaseConnection $connection): int
    {
        return $connection->execute('DELETE FROM wt_notes');
    }

    private static function countNotes(DatabaseConnection $connection): mixed
    {
        return $connection->fetchOne('SELECT COUNT(*) AS n FROM wt_notes')['n'] ?? null;
    }

    /** @param \Closure(): mixed $call */
    private function assertFails(\Closure $call): void
    {
        try {
            $call();
            self::fail('The failure of the operation was swallowed.');
        } catch (\DomainException $failure) {
            self::assertSame('no', $failure->getMessage());
        }
    }
}
