<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit;

use KaririCode\ORM\Exception\MissingTenantContextException;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── TenantContextTest ────────────────────────────────────────────────

final class TenantContextTest extends TestCase
{
    #[Test]
    public function setAndCurrent(): void
    {
        $ctx = new TenantContext();
        $ctx->set('tenant-abc');

        self::assertSame('tenant-abc', $ctx->current());
        self::assertTrue($ctx->isActive());
    }

    #[Test]
    public function clearRemovesTenant(): void
    {
        $ctx = new TenantContext();
        $ctx->set('tenant-abc');
        $ctx->clear();

        self::assertNull($ctx->current());
        self::assertFalse($ctx->isActive());
    }

    #[Test]
    #[Group('fail-closed')]
    public function requireThrowsWhenNoTenant(): void
    {
        $ctx = new TenantContext();

        $this->expectException(MissingTenantContextException::class);
        $this->expectExceptionCode(5271);

        $ctx->require();
    }

    #[Test]
    public function requireReturnsTenantWhenActive(): void
    {
        $ctx = new TenantContext();
        $ctx->set('my-tenant');

        self::assertSame('my-tenant', $ctx->require());
    }

    #[Test]
    public function defaultIsNotActive(): void
    {
        $ctx = new TenantContext();
        self::assertFalse($ctx->isActive());
        self::assertNull($ctx->current());
    }
}
