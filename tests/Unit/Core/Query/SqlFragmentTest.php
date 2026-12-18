<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Query;

use KaririCode\ORM\Core\Query\SqlFragment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── SqlFragmentTest ──────────────────────────────────────────────────

final class SqlFragmentTest extends TestCase
{
    #[Test]
    public function ofCreatesFragmentWithSqlAndBindings(): void
    {
        $frag = SqlFragment::of('status = :status', ['status' => 'active']);

        self::assertSame('status = :status', $frag->sql);
        self::assertSame(['status' => 'active'], $frag->bindings);
    }

    #[Test]
    public function emptyCreatesBlankFragment(): void
    {
        $frag = SqlFragment::empty();

        self::assertSame('', $frag->sql);
        self::assertSame([], $frag->bindings);
        self::assertTrue($frag->isEmpty());
    }

    #[Test]
    public function mergeJoinsFragmentsWithSpace(): void
    {
        $left  = SqlFragment::of('a = :a', ['a' => 1]);
        $right = SqlFragment::of('AND b = :b', ['b' => 2]);

        $merged = $left->merge($right);

        self::assertSame('a = :a AND b = :b', $merged->sql);
        self::assertSame(['a' => 1, 'b' => 2], $merged->bindings);
    }

    #[Test]
    public function mergeWithEmptyRightReturnsLeft(): void
    {
        $left  = SqlFragment::of('a = :a', ['a' => 1]);
        $empty = SqlFragment::empty();

        self::assertSame($left, $left->merge($empty));
    }

    #[Test]
    public function mergeWithEmptyLeftBuildsOnlyRight(): void
    {
        $empty = SqlFragment::empty();
        $right = SqlFragment::of('b = :b', ['b' => 2]);

        $merged = $empty->merge($right);

        self::assertSame('b = :b', $merged->sql);
    }

    #[Test]
    public function mergeLaterBindingsOverrideEarlier(): void
    {
        $left  = SqlFragment::of('a = :key', ['key' => 1]);
        $right = SqlFragment::of('AND b = :key', ['key' => 99]);

        $merged = $left->merge($right);

        // Later binding wins — callers must use unique names
        self::assertSame(99, $merged->bindings['key']);
    }
}
