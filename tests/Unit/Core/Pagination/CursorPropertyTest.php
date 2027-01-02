<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Pagination;

use KaririCode\ORM\Core\Pagination\CompositeCursorPage;
use KaririCode\ORM\Core\Pagination\CursorPage;
use KaririCode\ORM\Exception\InvalidCursorException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

// ── CursorPropertyTest ───────────────────────────────────────────────

/**
 * What a cursor claims, over generated input (Specification 4.11.0 §19.3): it
 * gives back the map that it was made of, a URL takes it as it is, and what
 * is no cursor gives no map. CursorDecodingTest has the examples.
 */
#[CoversClass(CompositeCursorPage::class)]
#[CoversClass(CursorPage::class)]
final class CursorPropertyTest extends TestCase
{
    private const int CASES = 200;

    private Randomizer $random;

    #[Test]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    public function aMapComesBackAsItWas(int $seed): void
    {
        $this->random = new Randomizer(new Mt19937($seed));
        for ($case = 1; $case <= self::CASES; ++$case) {
            $values = $this->anyMap();
            $cursor = CursorPage::encodeCursor($values);

            self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/D', $cursor, "seed {$seed}, case {$case}");
            self::assertSame($values, CursorPage::decodeCursor($cursor), "seed {$seed}, case {$case}");
            self::assertSame($values, CompositeCursorPage::decodeCursor($cursor), "seed {$seed}, case {$case}");
        }
    }

    /** Cut, with bytes of another or with some in the wrong place: a client may send anything. */
    #[Test]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[Group('fail-closed')]
    public function aDamagedCursorIsAMapOfColumnsOrRefused(int $seed): void
    {
        $this->random = new Randomizer(new Mt19937($seed));
        $outcomes     = ['refused' => 0, 'a map' => 0];
        for ($case = 1; $case <= self::CASES; ++$case) {
            $cursor  = CursorPage::encodeCursor($this->anyMap());
            $from    = $this->random->getInt(0, strlen($cursor) - 1);
            $damaged = match ($this->random->getInt(0, 2)) {
                0       => substr($cursor, 0, $from),
                1       => substr_replace($cursor, substr(CursorPage::encodeCursor($this->anyMap()), 0, 4), $from, 4),
                default => substr_replace($cursor, $this->random->getBytesFromString('ABCabc012-_', 1), $from, 1),
            };
            ++$outcomes[self::outcomeOf($damaged)];
        }

        self::assertGreaterThan(0, $outcomes['refused'], "seed {$seed}");
        self::assertGreaterThan(0, $outcomes['a map'], "seed {$seed}: it is not signed, so its values are never trusted");
    }

    #[Test]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[Group('fail-closed')]
    public function aByteThatNoCursorHasIsRefused(int $seed): void
    {
        $this->random = new Randomizer(new Mt19937($seed));
        for ($case = 1; $case <= self::CASES; ++$case) {
            $cursor = CursorPage::encodeCursor($this->anyMap());
            $byte   = $this->random->getBytesFromString("\xFF\x00%\"'{}[];:,.!?*", 1);

            self::assertSame('refused', self::outcomeOf(substr_replace($cursor, $byte, $this->random->getInt(0, strlen($cursor)), 0)), "seed {$seed}, case {$case}");
        }
    }

    /** @return 'refused'|'a map' what decoding gives; any other result fails the test */
    private static function outcomeOf(string $cursor): string
    {
        try {
            $values = CompositeCursorPage::decodeCursor($cursor);
        } catch (InvalidCursorException $refusal) {
            self::assertSame(5230, $refusal->getCode());

            return 'refused';
        }
        self::assertSame(array_filter($values, is_string(...), ARRAY_FILTER_USE_KEY), $values);

        return 'a map';
    }

    /** @return non-empty-array<string, mixed> */
    private function anyMap(): array
    {
        $map = ['id' => $this->random->getInt(PHP_INT_MIN, PHP_INT_MAX)];
        for ($columns = $this->random->getInt(0, 3); $columns > 0; --$columns) {
            $map['c' . bin2hex($this->random->getBytes(2))] = match ($this->random->getInt(0, 4)) {
                0       => null,
                1       => $this->random->getInt(0, 1) === 1,
                2       => $this->random->getFloat(-1e6, 1e6),
                3       => '2026-01-15 09:00:00.' . $this->random->getInt(100000, 999999),
                default => $this->anyText(),
            };
        }

        return $map;
    }

    /** Of any characters, those included that JSON, base64 and a URL escape. */
    private function anyText(): string
    {
        $text = '';
        for ($length = $this->random->getInt(0, 12); $length > 0; --$length) {
            $text .= match ($this->random->getInt(0, 3)) {
                0       => $this->random->getBytesFromString("\"\\/+-_=&?%\0\n\t", 1),
                1       => mb_chr($this->random->getInt(0x20, 0x2FF)),
                2       => mb_chr($this->random->getInt(0x1F300, 0x1FAFF)),
                default => $this->random->getBytesFromString('abcXYZ019 ', 1),
            };
        }

        return $text;
    }
}
