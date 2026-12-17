<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Query;

use KaririCode\ORM\Exception\QueryDefinitionException;
use KaririCode\ORM\Core\Query\OrderBy;
use PHPUnit\Framework\TestCase;

// ── OrderByTest ──────────────────────────────────────────────────────

final class OrderByTest extends TestCase
{
    public function testAscFactory(): void
    {
        $order = OrderBy::asc('created_at');

        self::assertSame('created_at', $order->column);
        self::assertSame('ASC', $order->direction);
        self::assertSame('created_at ASC', $order->toSql());
    }

    public function testDescFactory(): void
    {
        $order = OrderBy::desc('created_at');

        self::assertSame('DESC', $order->direction);
        self::assertSame('created_at DESC', $order->toSql());
    }

    public function testOfAcceptsLowercase(): void
    {
        $order = OrderBy::of('name', 'asc');

        self::assertSame('ASC', $order->direction);
    }

    public function testOfThrowsOnInvalidDirection(): void
    {
        $this->expectException(QueryDefinitionException::class);
        $this->expectExceptionCode(5222);

        OrderBy::of('name', 'RANDOM');
    }
}
