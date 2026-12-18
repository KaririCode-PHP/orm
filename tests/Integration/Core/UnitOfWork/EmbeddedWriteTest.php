<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\CrateFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\DimensionsFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\ListingFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\PriceFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── EmbeddedWriteTest ────────────────────────────────────────────────

/**
 * The columns of #[Embedded] objects are written by INSERT and UPDATE, not
 * only read by hydration; a nullable embedded object is stored as NULL
 * columns and read back as null (SPEC-001 §3.1).
 */
final class EmbeddedWriteTest extends TestCase
{
    private InMemoryQueryLogger $log;
    private Connection $connection;
    private Session $session;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = Databases::sqlite($this->log);
        $this->connection->execute(
            'CREATE TABLE listings (id INTEGER PRIMARY KEY, title TEXT NOT NULL, price_amount INTEGER NOT NULL, price_currency TEXT NOT NULL, sale_amount INTEGER NULL, sale_currency TEXT NULL)',
        );
        $this->session = SessionFactory::create($this->connection);
        $this->log->reset();
    }

    #[Test]
    public function insertWritesTheColumnsOfEveryEmbeddedObject(): void
    {
        $this->session->persist(new ListingFixture(1, 'Lamp', new PriceFixture(1999, 'BRL')));
        $this->session->flush();

        $insert = $this->statements('INSERT INTO listings');
        self::assertCount(1, $insert);
        self::assertSame(
            'INSERT INTO listings (id, title, price_amount, price_currency, sale_amount, sale_currency) VALUES (:id, :title, :price_amount, :price_currency, :sale_amount, :sale_currency)',
            $insert[0]['sql'],
        );
        self::assertSame(
            ['id' => 1, 'title' => 'Lamp', 'price_amount' => 1999, 'price_currency' => 'BRL', 'sale_amount' => null, 'sale_currency' => null],
            $this->row(1),
        );
    }

    #[Test]
    public function aReplacedEmbeddedObjectUpdatesOnlyTheColumnsThatChanged(): void
    {
        $listing = $this->stored(new ListingFixture(1, 'Lamp', new PriceFixture(1999, 'BRL')));

        $listing->price = new PriceFixture(2499, 'BRL');
        $this->session->flush();

        $update = $this->statements('UPDATE listings');
        self::assertCount(1, $update);
        self::assertSame('UPDATE listings SET price_amount = :__set_price_amount WHERE id = :__where_id', $update[0]['sql']);
        self::assertSame(['__set_price_amount' => 2499, '__where_id' => 1], $update[0]['bindings']);
        self::assertSame(2499, $this->row(1)['price_amount']);
    }

    #[Test]
    public function anUnchangedEmbeddedObjectWritesNothing(): void
    {
        $listing = $this->stored(new ListingFixture(1, 'Lamp', new PriceFixture(1999, 'BRL')));

        $listing->price = new PriceFixture(1999, 'BRL');
        $this->session->flush();

        self::assertSame([], $this->statements('UPDATE listings'), 'an equal object is not a change');
    }

    #[Test]
    public function aNullableEmbeddedObjectIsStoredAsNullColumnsAndReadBackAsNull(): void
    {
        $this->stored(new ListingFixture(1, 'Lamp', new PriceFixture(1999, 'BRL')));
        $this->session->resetForRequest();

        $listing = $this->session->getRepository(ListingFixture::class)->find(1);
        self::assertInstanceOf(ListingFixture::class, $listing);
        self::assertNull($listing->sale);
        self::assertEquals(new PriceFixture(1999, 'BRL'), $listing->price);

        $listing->sale = new PriceFixture(1500, 'BRL');
        $this->session->flush();
        self::assertSame([1500, 'BRL'], [$this->row(1)['sale_amount'], $this->row(1)['sale_currency']]);

        $this->session->resetForRequest();
        $listing = $this->session->getRepository(ListingFixture::class)->find(1);
        self::assertInstanceOf(ListingFixture::class, $listing);
        self::assertEquals(new PriceFixture(1500, 'BRL'), $listing->sale, 'a stored nullable object reads back as an object');

        $listing->sale = null;
        $this->session->flush();
        self::assertSame([null, null], [$this->row(1)['sale_amount'], $this->row(1)['sale_currency']]);
    }

    #[Test]
    public function columnsMissingFromTheRowLeaveANullableObjectNull(): void
    {
        $listing = (new ReadonlyHydrator(new TypeRegistry()))->hydrate(
            (new AttributeReader())->read(ListingFixture::class),
            ['id' => 1, 'title' => 'Lamp', 'price_amount' => 1999, 'price_currency' => 'BRL'],
        );

        self::assertInstanceOf(ListingFixture::class, $listing);
        self::assertNull($listing->sale);
    }

    #[Test]
    public function staticAndVirtualPropertiesOfAnEmbeddedObjectAreNoColumns(): void
    {
        $this->connection->execute('CREATE TABLE crates (id INTEGER PRIMARY KEY, dim_width INTEGER NOT NULL, dim_height INTEGER NOT NULL)');
        $this->log->reset();

        $this->session->persist(new CrateFixture(1, new DimensionsFixture(width: 3, height: 4)));
        $this->session->flush();
        $this->session->resetForRequest();

        self::assertSame('INSERT INTO crates (id, dim_width, dim_height) VALUES (:id, :dim_width, :dim_height)', $this->statements('INSERT INTO crates')[0]['sql']);
        $crate = $this->session->getRepository(CrateFixture::class)->find(1);
        self::assertInstanceOf(CrateFixture::class, $crate);
        self::assertSame(12, $crate->size->area);
    }

    /** Persists and flushes $listing, then forgets the statements that took. */
    private function stored(ListingFixture $listing): ListingFixture
    {
        $this->session->persist($listing);
        $this->session->flush();
        $this->log->reset();

        return $listing;
    }

    /** @return list<array{sql: string, bindings: array<int|string, mixed>, durationMs: float}> */
    private function statements(string $prefix): array
    {
        return array_values(array_filter($this->log->all(), static fn(array $entry): bool => str_starts_with($entry['sql'], $prefix)));
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        return $this->connection->fetchOne('SELECT * FROM listings WHERE id = :id', ['id' => $id]) ?? [];
    }
}
