<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Sequence;

use KaririCode\ORM\Core\Bulk\BulkOperator;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Sequence\Fixture\InvoiceFixture;
use KaririCode\ORM\Tests\Integration\Sequence\Fixture\PooledInvoiceFixture;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── SequenceIdTestCase ───────────────────────────────────────────────

/**
 * #[Id(strategy: 'sequence')] against a database with sequences: the id is
 * taken at persist(), before the flush, and an allocation size of n takes
 * one value per n ids.
 */
abstract class SequenceIdTestCase extends TestCase
{
    protected Connection          $connection;
    protected InMemoryQueryLogger $log;
    protected Session             $session;

    protected bool $nativeSequences = true;

    abstract protected function connect(InMemoryQueryLogger $logger): Connection;

    /** @return list<string> DDL for the invoices and pooled_invoices tables and their sequences, fresh */
    abstract protected function schema(): array;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = $this->connect($this->log);
        foreach ($this->schema() as $ddl) {
            $this->connection->execute($ddl);
        }
        $this->session = SessionFactory::create($this->connection);
    }

    #[Test]
    public function persistGivesTheIdBeforeTheFlush(): void
    {
        if (!$this->nativeSequences) {
            $this->expectException(\KaririCode\ORM\Exception\SequenceNotSupportedException::class);
        }
        $first  = new InvoiceFixture('INV-1');
        $second = new InvoiceFixture('INV-2');

        $this->session->persist($first);
        $this->session->persist($second);
        self::assertSame([1, 2], [$first->id, $second->id]);

        $this->session->flush();
        self::assertSame(
            [['id' => 1, 'number' => 'INV-1'], ['id' => 2, 'number' => 'INV-2']],
            array_map(static fn(array $row): array => ['id' => filter_var($row['id'], FILTER_VALIDATE_INT), 'number' => $row['number']], $this->connection->fetchAll('SELECT id, number FROM invoices ORDER BY id')),
        );
    }

    #[Test]
    public function anAllocationSizeTakesOneValuePerBlock(): void
    {
        if (!$this->nativeSequences) {
            $this->expectException(\KaririCode\ORM\Exception\SequenceNotSupportedException::class);
        }
        $invoices = array_map(static fn(int $n): PooledInvoiceFixture => new PooledInvoiceFixture("P-{$n}"), [1, 2, 3, 4]);
        foreach ($invoices as $invoice) {
            $this->session->persist($invoice);
        }
        $this->session->flush();

        self::assertSame([1, 2, 3, 4], array_map(static fn(PooledInvoiceFixture $i): ?int => $i->id, $invoices));
        self::assertSame(2, $this->sequenceCalls(), 'the blocks 1–3 and 4–6');
    }

    #[Test]
    public function anIdSetBeforePersistIsKept(): void
    {
        $invoice     = new PooledInvoiceFixture('P-100');
        $invoice->id = 100;

        $this->session->persist($invoice);
        $this->session->flush();

        self::assertSame(100, $invoice->id);
        self::assertSame(0, $this->sequenceCalls());
    }

    #[Test]
    public function bulkInsertGivesEveryEntityAnId(): void
    {
        if (!$this->nativeSequences) {
            $this->expectException(\KaririCode\ORM\Exception\SequenceNotSupportedException::class);
        }
        $hydrator = new ReadonlyHydrator(new TypeRegistry());
        $bulk     = new BulkOperator($this->connection, new MetadataRegistry(new AttributeReader()), $hydrator);
        $invoices = [new InvoiceFixture('B-1'), new InvoiceFixture('B-2'), new InvoiceFixture('B-3')];

        self::assertSame(3, $bulk->insert($invoices));

        self::assertSame([1, 2, 3], array_map(static fn(InvoiceFixture $i): int => $i->id, $invoices));
        self::assertSame(3, filter_var($this->connection->fetchOne('SELECT COUNT(*) AS n FROM invoices')['n'] ?? null, FILTER_VALIDATE_INT));
    }

    private function sequenceCalls(): int
    {
        return count(array_filter(
            $this->log->all(),
            static fn(array $entry): bool => stripos($entry['sql'], 'nextval') !== false,
        ));
    }
}
