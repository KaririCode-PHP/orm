<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Query;

use KaririCode\ORM\Exception\InvalidOrderDirectionException;
use KaririCode\ORM\Core\Query\OrderBy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── OrderByTest ──────────────────────────────────────────────────────

final class OrderByTest extends TestCase
{
    #[Test]
    public function ascFactory(): void
    {
        $order = OrderBy::asc('created_at');

        self::assertSame('created_at', $order->column);
        self::assertSame('ASC', $order->direction);
        self::assertSame('created_at ASC', $order->toSql());
    }

    #[Test]
    public function descFactory(): void
    {
        $order = OrderBy::desc('created_at');

        self::assertSame('DESC', $order->direction);
        self::assertSame('created_at DESC', $order->toSql());
    }

    #[Test]
    public function ofAcceptsLowercase(): void
    {
        $order = OrderBy::of('name', 'asc');

        self::assertSame('ASC', $order->direction);
    }

    #[Test]
    public function ofThrowsOnInvalidDirection(): void
    {
        $this->expectException(InvalidOrderDirectionException::class);
        $this->expectExceptionCode(5222);

        OrderBy::of('name', 'RANDOM');
    }
}
