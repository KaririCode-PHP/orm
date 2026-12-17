<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\HydrationException;
use KaririCode\ORM\Exception\MappingException;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Schema\Dialect\MySqlDialect;
use KaririCode\ORM\Tests\Integration\EndToEnd\Fixture\ArticleFixture;
use KaririCode\ORM\Tests\Integration\Sequence\Fixture\InvoiceFixture;
use KaririCode\ORM\Tests\Integration\Sequence\Fixture\PooledInvoiceFixture;
use KaririCode\ORM\Core\UnitOfWork\SequenceGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// ── SequenceGeneratorTest ────────────────────────────────────────────

/**
 * The queries SequenceGenerator sends and the ids it hands out, against a
 * stub connection; PostgreSqlSequenceIdTest and MySqlSequenceIdTest run
 * them on the real servers.
 */
final class SequenceGeneratorTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>}> */
    private array $queries = [];

    public function testAssignWritesTheNextValueIntoTheId(): void
    {
        $invoice = new InvoiceFixture('INV-1');

        $this->generator('pgsql', [['id' => 41]])->assign((new AttributeReader())->read(InvoiceFixture::class), $invoice);

        self::assertSame(41, $invoice->id);
        self::assertSame([['SELECT nextval(:sequence) AS id', ['sequence' => 'invoices_id_seq']]], $this->queries);
    }

    public function testABlockServesAllocationSizeIdsBeforeTheNextValue(): void
    {
        $generator = $this->generator('pgsql', [['id' => '10'], ['id' => 20]]);
        $metadata  = (new AttributeReader())->read(PooledInvoiceFixture::class);

        $ids = [$generator->next($metadata), $generator->next($metadata), $generator->next($metadata), $generator->next($metadata)];

        self::assertSame([10, 11, 12, 20], $ids);
        self::assertCount(2, $this->queries);
    }

    public function testEachSequenceKeepsItsOwnBlock(): void
    {
        $generator = $this->generator('pgsql', [['id' => 1], ['id' => 50]]);
        $reader    = new AttributeReader();

        self::assertSame(1, $generator->next($reader->read(PooledInvoiceFixture::class)));
        self::assertSame(50, $generator->next($reader->read(InvoiceFixture::class)));
        self::assertSame(2, $generator->next($reader->read(PooledInvoiceFixture::class)), 'the pooled block is untouched');
    }

    public function testAnIdAlreadySetIsLeftAlone(): void
    {
        $invoice     = new PooledInvoiceFixture('P-7');
        $invoice->id = 7;

        $this->generator('pgsql', [['id' => 99]])->assign((new AttributeReader())->read(PooledInvoiceFixture::class), $invoice);

        self::assertSame(7, $invoice->id);
        self::assertSame([], $this->queries);
    }

    public function testANullIdIsFilled(): void
    {
        $invoice = new PooledInvoiceFixture('P-null');

        $this->generator('pgsql', [['id' => 3]])->assign((new AttributeReader())->read(PooledInvoiceFixture::class), $invoice);

        self::assertSame(3, $invoice->id);
    }

    public function testOtherStrategiesAreLeftAlone(): void
    {
        $article = new ArticleFixture('Draft', 'draft');

        $this->generator('pgsql', [['id' => 99]])->assign((new AttributeReader())->read(ArticleFixture::class), $article);

        self::assertFalse((new \ReflectionProperty($article, 'id'))->isInitialized($article));
        self::assertSame([], $this->queries);
    }

    public function testMariaDbGetsTheQuotedName(): void
    {
        $this->generator('mysql', [['id' => 5]])->next((new AttributeReader())->read(InvoiceFixture::class));

        self::assertSame([['SELECT NEXTVAL(`invoices_id_seq`) AS id', []]], $this->queries);
    }

    public function testAGivenDialectWinsOverTheDriver(): void
    {
        $connection = self::createStub(DatabaseConnection::class);
        $connection->method('driverName')->willReturn('pgsql');
        $connection->method('fetchOne')->willReturnCallback(function (string $sql): array {
            $this->queries[] = [$sql, []];

            return ['id' => 1];
        });

        (new SequenceGenerator(connection: $connection, dialect: new MySqlDialect()))->next((new AttributeReader())->read(InvoiceFixture::class));

        self::assertSame('SELECT NEXTVAL(`invoices_id_seq`) AS id', $this->queries[0][0] ?? null);
    }

    public function testSqliteHasNoSequences(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionCode(5342);

        $this->generator('sqlite', [])->next((new AttributeReader())->read(InvoiceFixture::class));
    }

    /** @return iterable<string, array{array<string, mixed>|null}> */
    public static function answersThatAreNoId(): iterable
    {
        yield 'not a number' => [['id' => 'x']];
        yield 'no row' => [null];
        yield 'a fraction' => [['id' => '1.5']];
    }

    /** @param array<string, mixed>|null $answer */
    #[DataProvider('answersThatAreNoId')]
    public function testAnAnswerThatIsNoIntegerIsRefused(?array $answer): void
    {
        $this->expectException(HydrationException::class);
        $this->expectExceptionCode(5215);

        $this->generator('pgsql', [$answer])->next((new AttributeReader())->read(InvoiceFixture::class));
    }

    /** @param list<array<string, mixed>|null> $answers what the sequence queries return, in order */
    private function generator(string $driver, array $answers): SequenceGenerator
    {
        $connection = self::createStub(DatabaseConnection::class);
        $connection->method('driverName')->willReturn($driver);
        $connection->method('fetchOne')->willReturnCallback(function (string $sql, array $bindings = []) use (&$answers): ?array {
            /** @var array<string, mixed> $bindings */
            $this->queries[] = [$sql, $bindings];

            return array_shift($answers);
        });

        return new SequenceGenerator($connection);
    }
}
