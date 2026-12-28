<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository;

use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\Repository\GenericRepository;
use KaririCode\ORM\Core\Repository\RepositoryFactory;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Exception\EntityClassNotFoundException;
use KaririCode\ORM\Exception\InvalidRepositoryClassException;
use KaririCode\ORM\Exception\TenantBoundaryException;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\LeafletFixture;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\MemoFixture;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\Repository\MemoFixtureRepository;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\ScopedLedgerRepository;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\CountryFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedNoteFixture;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── RepositoryFactoryTest ────────────────────────────────────────────

/** Which repository serves an entity (ADR-003). */
final class RepositoryFactoryTest extends TestCase
{
    private TenantContext $tenant;
    private RepositoryFactory $repositories;

    protected function setUp(): void
    {
        $connection = Databases::sqlite();
        $metadata   = new MetadataRegistry(new AttributeReader());
        $hydrator   = new ReadonlyHydrator(new TypeRegistry());
        $map        = new IdentityMap();
        $unitOfWork = new UnitOfWork($connection, $metadata, $map, $hydrator, new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry());
        $loader     = (new RelationLoader($metadata, $hydrator, $map, $connection))->withUnitOfWork($unitOfWork);

        $this->tenant       = new TenantContext();
        $this->repositories = new RepositoryFactory(new TenantConnectionFactory($connection, $this->tenant), $metadata, $hydrator, $map, $unitOfWork, $loader);
    }

    #[Test]
    public function theOneNamedAfterTheEntityIsFoundAndAGenericOneServesTheRest(): void
    {
        self::assertInstanceOf(MemoFixtureRepository::class, $this->repositories->for(MemoFixture::class));
        self::assertInstanceOf(GenericRepository::class, $this->repositories->for(CountryFixture::class));
    }

    #[Test]
    public function aRegisteredOneIsUsedAndKeptUntilTheReset(): void
    {
        $this->repositories->register(ScopedNoteFixture::class, ScopedLedgerRepository::class);
        $first = $this->repositories->for(ScopedNoteFixture::class);

        self::assertInstanceOf(ScopedLedgerRepository::class, $first);
        self::assertSame($first, $this->repositories->for(ScopedNoteFixture::class));

        $this->repositories->reset();
        $second = $this->repositories->for(ScopedNoteFixture::class);
        self::assertInstanceOf(ScopedLedgerRepository::class, $second, 'the registration stays');
        self::assertNotSame($first, $second);
    }

    #[Test]
    public function aClassThatIsNoRepositoryIsRefusedByName(): void
    {
        try {
            $this->repositories->register(MemoFixture::class, \stdClass::class);
            self::fail('stdClass is no repository');
        } catch (InvalidRepositoryClassException $refused) {
            self::assertSame(\stdClass::class, $refused->class);
        }

        $this->expectException(InvalidRepositoryClassException::class);
        $this->expectExceptionMessage('LeafletFixtureRepository');
        $this->repositories->for(LeafletFixture::class);
    }

    #[Test]
    public function anEntityClassThatDoesNotExistIsNamed(): void
    {
        $this->expectException(EntityClassNotFoundException::class);
        $this->expectExceptionMessage('App\Missing');
        // @phpstan-ignore argument.type, argument.templateType (a class name from a configuration can be wrong)
        $this->repositories->for('App\Missing');
    }

    #[Test]
    #[Group('fail-closed')]
    public function rawSqlOnATenantScopedTableIsRefused(): void
    {
        $this->repositories->register(ScopedNoteFixture::class, ScopedLedgerRepository::class);
        $this->tenant->set('acme');
        $ledger = $this->repositories->for(ScopedNoteFixture::class);
        self::assertInstanceOf(ScopedLedgerRepository::class, $ledger);

        $this->expectException(TenantBoundaryException::class);
        $ledger->ofEveryTenant();
    }
}
