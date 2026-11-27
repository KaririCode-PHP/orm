<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\ReadModel;

use KaririCode\ORM\ReadModel\ReadModelHydrator;
use KaririCode\ORM\ReadModel\ReadModel;
use PHPUnit\Framework\TestCase;

// ── ReadModelHydratorTest ────────────────────────────────────────────

final class ReadModelHydratorTest extends TestCase
{
    private ReadModelHydrator $hydrator;

    protected function setUp(): void
    {
        $this->hydrator = new ReadModelHydrator();
    }

    public function testHydratesSimpleReadModel(): void
    {
        $row = ['id' => 'uuid-1', 'status' => 'active', 'item_count' => 5, 'total' => 99.90];

        $result = $this->hydrator->hydrate(OrderSummaryView::class, $row);

        self::assertInstanceOf(OrderSummaryView::class, $result);
        self::assertSame('uuid-1', $result->id);
        self::assertSame('active', $result->status);
        self::assertSame(5, $result->itemCount);
        self::assertSame(99.90, $result->total);
    }

    public function testHydratesAllRowsInBatch(): void
    {
        $rows = [
            ['id' => 'a', 'status' => 'pending', 'item_count' => 1, 'total' => 10.0],
            ['id' => 'b', 'status' => 'sent',    'item_count' => 2, 'total' => 20.0],
        ];

        $results = $this->hydrator->hydrateAll(OrderSummaryView::class, $rows);

        self::assertCount(2, $results);
        self::assertSame('a', $results[0]->id);
        self::assertSame('b', $results[1]->id);
    }

    public function testUsesDefaultValueForMissingColumn(): void
    {
        $row = ['id' => 'x', 'status' => 'pending', 'item_count' => 0];
        // 'total' missing — should fall back to constructor default (0.0)

        $result = $this->hydrator->hydrate(OrderSummaryView::class, $row);
        self::assertSame(0.0, $result->total);
    }

    public function testCoercesStringToInt(): void
    {
        $row = ['id' => 'y', 'status' => 'ok', 'item_count' => '7', 'total' => '3.14'];

        $result = $this->hydrator->hydrate(OrderSummaryView::class, $row);

        self::assertSame(7, $result->itemCount);
        self::assertSame(3.14, $result->total);
    }
}

// ── Fixture ──────────────────────────────────────────────────────────

final readonly class OrderSummaryView implements ReadModel
{
    public function __construct(
        public string $id,
        public string $status,
        public int    $itemCount = 0,
        public float  $total     = 0.0,
    ) {}
}
