<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Exception;

use KaririCode\ORM\Exception\QueryDefinitionException;
use KaririCode\ORM\Exception\SpecificationException;
use PHPUnit\Framework\TestCase;

// ── QuotedIdentifierTest ─────────────────────────────────────────────

/**
 * A property or field name a request can supply is quoted as a JSON string
 * and its control characters escaped, so it cannot forge a log line
 * (ADR-019, E-047).
 */
final class QuotedIdentifierTest extends TestCase
{
    public function testTheNamesARequestCanSupplyAreQuoted(): void
    {
        self::assertSame(
            '[ORM_5225] App\Order has no mapped property "total\nINFO forged".',
            QueryDefinitionException::unknownProperty('App\Order', "total\nINFO forged")->getMessage(),
        );
        self::assertSame(
            '[ORM_5301] App\Order specifications do not support the field "status".',
            SpecificationException::unsupportedField('App\Order', 'status')->getMessage(),
        );
        self::assertSame(
            '[ORM_5302] Invalid value for specification field "status".',
            SpecificationException::invalidValue('status', 'secret value')->getMessage(),
        );
    }
}
