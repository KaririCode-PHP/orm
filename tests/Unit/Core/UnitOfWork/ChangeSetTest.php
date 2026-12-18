<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork;

use KaririCode\ORM\Core\UnitOfWork\ChangeSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ChangeSetTest ────────────────────────────────────────────────────

final class ChangeSetTest extends TestCase
{
    #[Test]
    public function emptyChangeSet(): void
    {
        $cs = new ChangeSet([]);

        self::assertTrue($cs->isEmpty());
        self::assertSame([], $cs->currentValues());
        self::assertSame([], $cs->originalValues());
    }

    #[Test]
    public function currentValues(): void
    {
        $cs = new ChangeSet([
            'status'  => ['pending', 'active'],
            'name'    => ['old', 'new'],
        ]);

        self::assertSame(['status' => 'active', 'name' => 'new'], $cs->currentValues());
    }

    #[Test]
    public function originalValues(): void
    {
        $cs = new ChangeSet([
            'status' => ['pending', 'active'],
        ]);

        self::assertSame(['status' => 'pending'], $cs->originalValues());
    }

    #[Test]
    public function nonEmptyIsNotEmpty(): void
    {
        $cs = new ChangeSet(['col' => ['a', 'b']]);

        self::assertFalse($cs->isEmpty());
    }
}
