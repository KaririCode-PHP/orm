<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Cache;

use KaririCode\ORM\Core\Bulk\BulkOperator;
use KaririCode\ORM\Core\Cache\SecondLevelCache;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Core\UnitOfWork\EntityState;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Cache\Fixture\CurrencyFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── EntityCacheReadThroughTest ───────────────────────────────────────

/**
 * The second-level cache across sessions that share it: find() reads
 * through it, a flush evicts what it changed after the commit, a rollback
 * evicts nothing, BulkOperator evicts the class (SPEC-001 §11.1).
 */
final class EntityCacheReadThroughTest extends TestCase
{
    private InMemoryQueryLogger $log;
    private Connection          $connection;
    private MetadataRegistry    $metadata;
    private SecondLevelCache    $cache;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = Databases::sqlite($this->log);
        $this->connection->execute('CREATE TABLE currencies (code TEXT PRIMARY KEY, name TEXT NOT NULL, deleted_at TEXT NULL)');
        $this->connection->execute("INSERT INTO currencies (code, name) VALUES ('BRL', 'Real'), ('USD', 'Dollar')");
        $this->metadata = new MetadataRegistry(new AttributeReader());
        $this->metadata->get(CurrencyFixture::class);
        $this->cache = new SecondLevelCache($this->metadata);
    }

    #[Test]
    public function aSecondSessionGetsTheRowFromTheCache(): void
    {
        $this->session()->getRepository(CurrencyFixture::class)->find('BRL');
        $this->log->reset();

        $session  = $this->session();
        $currency = $session->getRepository(CurrencyFixture::class)->find('BRL');

        self::assertInstanceOf(CurrencyFixture::class, $currency);
        self::assertSame('Real', $currency->name);
        self::assertSame([], $this->selects(), 'no query');
        self::assertSame(1, $currency->loads, 'a hit is loaded like a row');
        self::assertSame(EntityState::Managed, $session->stateOf($currency));
    }

    #[Test]
    public function aFlushEvictsWhatItChangedSoTheNextReadSeesIt(): void
    {
        $this->session()->getRepository(CurrencyFixture::class)->find('BRL');

        $writer   = $this->session();
        $currency = $writer->getRepository(CurrencyFixture::class)->find('BRL');
        self::assertInstanceOf(CurrencyFixture::class, $currency);
        $currency->name = 'Brazilian real';
        $writer->flush();
        $this->log->reset();

        self::assertSame('Brazilian real', $this->session()->getRepository(CurrencyFixture::class)->find('BRL')?->name);
        self::assertCount(1, $this->selects(), 'the evicted row is read again');
    }

    #[Test]
    public function aRemovalEvictsTheRow(): void
    {
        $this->session()->getRepository(CurrencyFixture::class)->find('USD');

        $writer   = $this->session();
        $currency = $writer->getRepository(CurrencyFixture::class)->find('USD');
        self::assertInstanceOf(CurrencyFixture::class, $currency);
        $writer->remove($currency);
        $writer->flush();

        self::assertNull($this->session()->getRepository(CurrencyFixture::class)->find('USD'), 'soft-deleted, not served from the cache');
    }

    #[Test]
    public function aRolledBackFlushEvictsNothing(): void
    {
        $this->session()->getRepository(CurrencyFixture::class)->find('BRL');

        try {
            $this->session()->transactional(static function (Session $session): void {
                $currency = $session->getRepository(CurrencyFixture::class)->find('BRL');
                self::assertInstanceOf(CurrencyFixture::class, $currency);
                $currency->name = 'Never committed';
                $session->flush();

                throw new \DomainException('rolled back');
            });
        } catch (\DomainException) {
        }
        $this->log->reset();

        self::assertSame('Real', $this->session()->getRepository(CurrencyFixture::class)->find('BRL')?->name);
        self::assertSame([], $this->selects(), 'the cached row is still the committed one');
    }

    #[Test]
    public function withTrashedNeitherReadsNorFillsTheCache(): void
    {
        $repository = $this->session()->getRepository(CurrencyFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $repository);
        $repository->withTrashed()->find('BRL');
        $this->log->reset();

        $this->session()->getRepository(CurrencyFixture::class)->find('BRL');

        self::assertCount(1, $this->selects());
    }

    #[Test]
    public function aBulkUpdateEvictsTheClass(): void
    {
        $reader = $this->session()->getRepository(CurrencyFixture::class);
        $real   = $reader->find('BRL');
        $reader->find('USD');
        self::assertInstanceOf(CurrencyFixture::class, $real);
        $real->name = 'Real (bulk)';

        (new BulkOperator($this->connection, $this->metadata, new ReadonlyHydrator(new TypeRegistry())))->withCache($this->cache)->update([$real], ['name']);
        $this->log->reset();

        $session = $this->session()->getRepository(CurrencyFixture::class);
        self::assertSame('Real (bulk)', $session->find('BRL')?->name);
        self::assertSame('Dollar', $session->find('USD')?->name);
        self::assertCount(2, $this->selects(), 'both rows of the class were dropped');
    }

    /** The row that the transaction had changed answered other requests until its TTL ended, although it was never committed. */
    #[Test]
    #[Group('fail-closed')]
    public function aRowReadInsideATransactionIsNotCached(): void
    {
        try {
            $this->session()->transactional(static function (Session $session): void {
                $currency = $session->getRepository(CurrencyFixture::class)->find('BRL');
                self::assertInstanceOf(CurrencyFixture::class, $currency);
                $currency->name = 'Never committed';
                $session->flush();
                $session->clear();
                self::assertSame('Never committed', $session->getRepository(CurrencyFixture::class)->find('BRL')?->name);

                throw new \DomainException('rolled back');
            });
        } catch (\DomainException) {
        }

        self::assertSame('Real', $this->session()->getRepository(CurrencyFixture::class)->find('BRL')?->name);
    }

    /** The cached row was older than the change, because the eviction waits for the commit. */
    #[Test]
    #[Group('fail-closed')]
    public function aTransactionSeesItsOwnChangeOfACachedRow(): void
    {
        $this->session()->getRepository(CurrencyFixture::class)->find('BRL');

        $this->session()->transactional(static function (Session $session): void {
            $currency = $session->getRepository(CurrencyFixture::class)->find('BRL');
            self::assertInstanceOf(CurrencyFixture::class, $currency);
            $currency->name = 'Brazilian real';
            $session->flush();
            $session->clear();

            self::assertSame('Brazilian real', $session->getRepository(CurrencyFixture::class)->find('BRL')?->name);
        });
        $this->log->reset();

        self::assertSame('Brazilian real', $this->session()->getRepository(CurrencyFixture::class)->find('BRL')?->name);
        self::assertCount(1, $this->selects(), 'evicted after the commit');
    }

    private function session(): Session
    {
        return SessionFactory::create(connection: $this->connection, cache: $this->cache);
    }

    /** @return list<string> */
    private function selects(): array
    {
        return array_values(array_filter(
            array_column($this->log->all(), 'sql'),
            static fn(string $sql): bool => str_starts_with($sql, 'SELECT') && str_contains($sql, 'currencies'),
        ));
    }
}
