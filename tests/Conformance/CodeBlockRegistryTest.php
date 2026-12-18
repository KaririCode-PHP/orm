<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Conformance;

use KaririCode\ORM\Exception\MissingIdPropertyException;
use KaririCode\Exception\ErrorCodeTable;
use KaririCode\ORM\Exception\OrmCode;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── CodeBlockRegistryTest ────────────────────────────────────────────

/**
 * OrmCode against the ecosystem registry of record, CODE-BLOCKS.md of
 * kariricode/exception, read from the installed package (ADR-019).
 */
final class CodeBlockRegistryTest extends TestCase
{
    private const string REGISTRY = __DIR__ . '/../../vendor/kariricode/exception/CODE-BLOCKS.md';

    private const int FIRST = 5200;

    private const int LAST = 5399;

    #[Test]
    public function ormCodeIsAValidCodeTable(): void
    {
        $table = new ErrorCodeTable(OrmCode::class);

        self::assertSame('ORM', $table->prefix);
        self::assertSame([self::FIRST, self::LAST], [$table->block->first, $table->block->last]);
    }

    #[Test]
    public function theRegistryLeavesTheBlockAndThePrefixToThisPackage(): void
    {
        $registry = file(self::REGISTRY, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($registry);
        $rows   = 0;
        $claims = 0;

        foreach ($registry as $line) {
            if (preg_match('/\A\| (\d{4})–(\d{4}) \| ([A-Z0-9—]+) \| ([^|]+?) \| (released|claimed|proposed|reserved) \|/u', $line, $row) !== 1) {
                continue;
            }

            ++$rows;
            $ours     = $row[4] === 'kariricode/orm';
            $overlaps = (int) $row[1] <= self::LAST && (int) $row[2] >= self::FIRST;
            if ($ours) {
                self::assertSame([(string) self::FIRST, (string) self::LAST, 'ORM'], [$row[1], $row[2], $row[3]], $line);
                self::assertContains($row[5], ['claimed', 'released'], $line);
                ++$claims;
            }

            self::assertFalse($overlaps && !$ours, 'block taken by ' . $row[4]);
            self::assertFalse(!$ours && $row[3] === 'ORM', 'prefix ORM taken by ' . $row[4]);
        }

        self::assertGreaterThan(30, $rows, 'the registry table was read');
        self::assertSame(1, $claims, 'the registry lists the block for kariricode/orm');
    }

    #[Test]
    public function aMessageOpensWithTheCodeAndGetCodeReturnsIt(): void
    {
        $exception = MissingIdPropertyException::on('App\\Order');

        self::assertSame(OrmCode::MissingIdProperty, $exception->errorCode);
        self::assertSame(5202, $exception->getCode());
        self::assertSame('[ORM_5202] App\\Order has no #[Id] property.', $exception->getMessage());
    }
}
