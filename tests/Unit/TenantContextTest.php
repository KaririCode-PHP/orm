<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit;

use KaririCode\ORM\Exception\TenancyException;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use PHPUnit\Framework\TestCase;

// ── TenantContextTest ────────────────────────────────────────────────

final class TenantContextTest extends TestCase
{
    public function testSetAndCurrent(): void
    {
        $ctx = new TenantContext();
        $ctx->set('tenant-abc');

        self::assertSame('tenant-abc', $ctx->current());
        self::assertTrue($ctx->isActive());
    }

    public function testClearRemovesTenant(): void
    {
        $ctx = new TenantContext();
        $ctx->set('tenant-abc');
        $ctx->clear();

        self::assertNull($ctx->current());
        self::assertFalse($ctx->isActive());
    }

    public function testRequireThrowsWhenNoTenant(): void
    {
        $ctx = new TenantContext();

        $this->expectException(TenancyException::class);
        $this->expectExceptionCode(5271);

        $ctx->require();
    }

    public function testRequireReturnsTenantWhenActive(): void
    {
        $ctx = new TenantContext();
        $ctx->set('my-tenant');

        self::assertSame('my-tenant', $ctx->require());
    }

    public function testDefaultIsNotActive(): void
    {
        $ctx = new TenantContext();
        self::assertFalse($ctx->isActive());
        self::assertNull($ctx->current());
    }
}
