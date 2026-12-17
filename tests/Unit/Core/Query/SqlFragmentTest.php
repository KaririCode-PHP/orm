<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Query;

use KaririCode\ORM\Core\Query\SqlFragment;
use PHPUnit\Framework\TestCase;

// ── SqlFragmentTest ──────────────────────────────────────────────────

final class SqlFragmentTest extends TestCase
{
    public function testOfCreatesFragmentWithSqlAndBindings(): void
    {
        $frag = SqlFragment::of('status = :status', ['status' => 'active']);

        self::assertSame('status = :status', $frag->sql);
        self::assertSame(['status' => 'active'], $frag->bindings);
    }

    public function testEmptyCreatesBlankFragment(): void
    {
        $frag = SqlFragment::empty();

        self::assertSame('', $frag->sql);
        self::assertSame([], $frag->bindings);
        self::assertTrue($frag->isEmpty());
    }

    public function testMergeJoinsFragmentsWithSpace(): void
    {
        $left  = SqlFragment::of('a = :a', ['a' => 1]);
        $right = SqlFragment::of('AND b = :b', ['b' => 2]);

        $merged = $left->merge($right);

        self::assertSame('a = :a AND b = :b', $merged->sql);
        self::assertSame(['a' => 1, 'b' => 2], $merged->bindings);
    }

    public function testMergeWithEmptyRightReturnsLeft(): void
    {
        $left  = SqlFragment::of('a = :a', ['a' => 1]);
        $empty = SqlFragment::empty();

        self::assertSame($left, $left->merge($empty));
    }

    public function testMergeWithEmptyLeftBuildsOnlyRight(): void
    {
        $empty = SqlFragment::empty();
        $right = SqlFragment::of('b = :b', ['b' => 2]);

        $merged = $empty->merge($right);

        self::assertSame('b = :b', $merged->sql);
    }

    public function testMergeLaterBindingsOverrideEarlier(): void
    {
        $left  = SqlFragment::of('a = :key', ['key' => 1]);
        $right = SqlFragment::of('AND b = :key', ['key' => 99]);

        $merged = $left->merge($right);

        // Later binding wins — callers must use unique names
        self::assertSame(99, $merged->bindings['key']);
    }
}
