<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Exception;

use KaririCode\ORM\Exception\UnsupportedSpecificationFieldException;
use KaririCode\ORM\Exception\UnknownPropertyException;
use KaririCode\ORM\Exception\InvalidSpecificationValueException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── QuotedIdentifierTest ─────────────────────────────────────────────

/**
 * A property or field name a request can supply is quoted as a JSON string
 * and its control characters escaped, so it cannot forge a log line
 * (ADR-019, E-047).
 */
final class QuotedIdentifierTest extends TestCase
{
    #[Test]
    public function theNamesARequestCanSupplyAreQuoted(): void
    {
        self::assertSame(
            '[ORM_5225] App\Order has no mapped property "total\nINFO forged".',
            UnknownPropertyException::named('App\Order', "total\nINFO forged")->getMessage(),
        );
        self::assertSame(
            '[ORM_5301] App\Order specifications do not support the field "status".',
            UnsupportedSpecificationFieldException::named('App\Order', 'status')->getMessage(),
        );
        self::assertSame(
            '[ORM_5302] Invalid value for specification field "status".',
            InvalidSpecificationValueException::forField('status', 'secret value')->getMessage(),
        );
    }
}
