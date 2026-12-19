<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\ReadModel;

use KaririCode\ORM\Core\ReadModel\ReadModelHydrator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ReadModelHydratorTest ────────────────────────────────────────────

final class ReadModelHydratorTest extends TestCase
{
    private ReadModelHydrator $hydrator;

    protected function setUp(): void
    {
        $this->hydrator = new ReadModelHydrator();
    }

    #[Test]
    public function plansKeepAliasPrecedenceAndDefaultsLocalToEachRow(): void
    {
        $items = $this->hydrator->hydrateAll(PlannedView::class, [
            ['item_code' => '007', 'itemCode' => 9, 'display_name' => 'first', 'displayName' => 'other'],
            ['item_code' => null, 'itemCode' => 8, 'display_name' => null, 'displayName' => 'second'],
            ['itemCode' => 3, 'display_name' => null],
            ['itemCode' => 4, 'created_at' => '2026-12-06 13:00:00.000000'],
        ]);

        self::assertSame('007', $items[0]->itemCode);
        self::assertSame(8, $items[1]->itemCode);
        self::assertSame(['first', 'second', 'anonymous', 'anonymous'], array_column($items, 'displayName'));
        self::assertNotSame($items[2]->marker, $items[3]->marker);
        self::assertNull($items[2]->createdAt);
        self::assertSame('2026-12-06T13:00:00+00:00', $items[3]->createdAt?->format(DATE_ATOM));
    }

    #[Test]
    public function plansKeepNeitherRowsNorInstancesAlive(): void
    {
        $marker = new \stdClass();
        $view = $this->hydrator->hydrate(PlannedView::class, ['itemCode' => 'one', 'marker' => $marker]);
        self::assertSame($marker, $view->marker);
        $value = \WeakReference::create($marker);
        $instance = \WeakReference::create($view);
        unset($view, $marker);
        self::assertNull($value->get());
        self::assertNull($instance->get());

        $empty = $this->hydrator->hydrate(EmptyView::class, []);
        self::assertSame('constructed', $empty->label);
        self::assertNotSame($empty, $this->hydrator->hydrate(EmptyView::class, []));
        $this->expectException(\TypeError::class);
        $this->hydrator->hydrate(PlannedView::class, []);
    }

    #[Test]
    public function hydratesSimpleReadModel(): void
    {
        $row = ['id' => 'uuid-1', 'status' => 'active', 'item_count' => 5, 'total' => 99.90];

        $result = $this->hydrator->hydrate(OrderSummaryView::class, $row);

        self::assertInstanceOf(OrderSummaryView::class, $result);
        self::assertSame('uuid-1', $result->id);
        self::assertSame('active', $result->status);
        self::assertSame(5, $result->itemCount);
        self::assertSame(99.90, $result->total);
    }

    #[Test]
    public function hydratesAllRowsInBatch(): void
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

    #[Test]
    public function usesDefaultValueForMissingColumn(): void
    {
        $row = ['id' => 'x', 'status' => 'pending', 'item_count' => 0];
        // 'total' missing — should fall back to constructor default (0.0)

        $result = $this->hydrator->hydrate(OrderSummaryView::class, $row);
        self::assertSame(0.0, $result->total);
    }

    #[Test]
    public function coercesStringToInt(): void
    {
        $row = ['id' => 'y', 'status' => 'ok', 'item_count' => '7', 'total' => '3.14'];

        $result = $this->hydrator->hydrate(OrderSummaryView::class, $row);

        self::assertSame(7, $result->itemCount);
        self::assertSame(3.14, $result->total);
    }

    #[Test]
    public function readsStoredDatesAsUtcInstantsWhateverTheDefaultZone(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('America/Fortaleza');
        try {
            $result = $this->hydrator->hydrate(ShipmentView::class, ['shipped_at' => '2026-12-06 13:00:00.000000', 'tags' => ['fragile', 'express']]);
        } finally {
            date_default_timezone_set($zone);
        }

        self::assertSame('2026-12-06T13:00:00+00:00', $result->shippedAt->format(\DATE_ATOM));
        self::assertSame(['fragile', 'express'], $result->tags, 'a type the hydrator does not convert passes through');
    }
}
