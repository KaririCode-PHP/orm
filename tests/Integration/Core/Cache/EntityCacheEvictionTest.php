<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Cache;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Cache\SecondLevelCache;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Cache\Fixture\BranchFixture;
use KaririCode\ORM\Tests\Integration\Core\Cache\Fixture\CurrencyFixture;
use KaririCode\ORM\Tests\Integration\Core\Cache\Fixture\RegionFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── EntityCacheEvictionTest ──────────────────────────────────────────

/**
 * Which rows a removal takes out of the second-level cache, and when: every
 * row that it reached, once the outermost transaction is committed and not
 * before (SPEC-001 §11.1).
 */
#[CoversClass(UnitOfWork::class)]
final class EntityCacheEvictionTest extends TestCase
{
    private InMemoryQueryLogger $log;
    private Connection          $connection;
    private SecondLevelCache    $cache;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = Databases::sqlite($this->log);
        foreach ([
            'CREATE TABLE regions (code TEXT PRIMARY KEY, deleted_at TEXT NULL)',
            'CREATE TABLE currencies (code TEXT PRIMARY KEY, name TEXT NOT NULL, region_code TEXT NOT NULL, deleted_at TEXT NULL)',
            'CREATE TABLE branches (id INTEGER PRIMARY KEY, city TEXT NOT NULL)',
            "INSERT INTO regions (code) VALUES ('south')",
            "INSERT INTO currencies (code, name, region_code) VALUES ('BRL', 'Real', 'south'), ('UYU', 'Peso', 'south'), ('USD', 'Dollar', 'north')",
            "INSERT INTO branches (city) VALUES ('Crato'), ('Iguatu')",
        ] as $sql) {
            $this->connection->execute($sql);
        }
        $metadata = new MetadataRegistry(new AttributeReader());
        array_map($metadata->get(...), [BranchFixture::class, CurrencyFixture::class]);
        $this->cache = new SecondLevelCache($metadata);
    }

    /**
     * They were served from the cache until their TTL ended, as if nothing had been deleted.
     *
     * @param list<string> $byName
     */
    #[Test]
    #[TestWith([[]], 'by the cascade alone')]
    #[TestWith([['BRL']], 'one of them also by name')]
    public function theRowsThatASoftDeleteCarriesOverToAreEvicted(array $byName): void
    {
        $this->readCurrencies();
        $writer = $this->session();
        foreach ($byName as $code) {
            $writer->remove(self::read($writer, CurrencyFixture::class, $code));
        }
        $writer->remove(self::read($writer, RegionFixture::class, 'south'));
        $writer->flush();

        self::assertSame(['BRL' => null, 'UYU' => null, 'USD' => 'Dollar'], $this->readCurrencies());
    }

    #[Test]
    public function aRollbackLeavesThemInTheCache(): void
    {
        $this->readCurrencies();
        try {
            $this->session()->transactional(self::removeTheRegionAndFail(...));
        } catch (\DomainException) {
        }

        $this->assertServedFromTheCache();
    }

    /** What the savepoint undid is not to be seen when the transaction around it is committed. */
    #[Test]
    public function aNestedStepThatFailsLeavesThemInTheCacheToo(): void
    {
        $this->readCurrencies();
        $this->session()->transactional(static function (Session $session): void {
            try {
                $session->transactional(self::removeTheRegionAndFail(...));
            } catch (\DomainException) {
            }
        });

        $this->assertServedFromTheCache();
    }

    /** It was evicted under the id that it has by the time of the commit, and the row that is gone was served still. */
    #[Test]
    public function oneThatIsPersistedAgainBeforeTheCommitIsEvictedUnderTheIdThatItHad(): void
    {
        self::assertSame('Crato', self::read($this->session(), BranchFixture::class, 1)->city);
        $this->session()->transactional(static function (Session $session): void {
            $branch = self::read($session, BranchFixture::class, 1);
            $session->remove($branch);
            $session->flush();
            $session->persist($branch);
            $session->flush();
            self::assertSame(3, $branch->id);
        });

        self::assertNull($this->session()->getRepository(BranchFixture::class)->find(1));
        self::assertSame('Crato', self::read($this->session(), BranchFixture::class, 3)->city);
    }

    private static function removeTheRegionAndFail(Session $session): never
    {
        $session->remove(self::read($session, RegionFixture::class, 'south'));
        $session->flush();

        throw new \DomainException('rolled back');
    }

    private function assertServedFromTheCache(): void
    {
        $this->log->reset();
        self::assertSame(['BRL' => 'Real', 'UYU' => 'Peso', 'USD' => 'Dollar'], $this->readCurrencies());
        self::assertSame([], $this->log->all(), 'no query');
    }

    /** @return array<string, string|null> by code, the name that another session finds; null for none */
    private function readCurrencies(): array
    {
        $currencies = $this->session()->getRepository(CurrencyFixture::class);
        $names      = [];
        foreach (['BRL', 'UYU', 'USD'] as $code) {
            $names[$code] = $currencies->find($code)?->name;
        }

        return $names;
    }

    /**
     * @template T of Entity
     * @param class-string<T> $class
     * @return T
     */
    private static function read(Session $session, string $class, int|string $id): Entity
    {
        $entity = $session->getRepository($class)->find($id);
        self::assertInstanceOf($class, $entity);

        return $entity;
    }

    private function session(): Session
    {
        return SessionFactory::create(connection: $this->connection, cache: $this->cache);
    }
}
