<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork;

use KaririCode\ORM\Core\UnitOfWork\ChangeSet;
use PHPUnit\Framework\TestCase;

// ── ChangeSetTest ────────────────────────────────────────────────────

final class ChangeSetTest extends TestCase
{
    public function testEmptyChangeSet(): void
    {
        $cs = new ChangeSet([]);

        self::assertTrue($cs->isEmpty());
        self::assertSame([], $cs->currentValues());
        self::assertSame([], $cs->originalValues());
    }

    public function testCurrentValues(): void
    {
        $cs = new ChangeSet([
            'status'  => ['pending', 'active'],
            'name'    => ['old', 'new'],
        ]);

        self::assertSame(['status' => 'active', 'name' => 'new'], $cs->currentValues());
    }

    public function testOriginalValues(): void
    {
        $cs = new ChangeSet([
            'status' => ['pending', 'active'],
        ]);

        self::assertSame(['status' => 'pending'], $cs->originalValues());
    }

    public function testNonEmptyIsNotEmpty(): void
    {
        $cs = new ChangeSet(['col' => ['a', 'b']]);

        self::assertFalse($cs->isEmpty());
    }
}
