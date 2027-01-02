<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
use KaririCode\ORM\Core\UnitOfWork\RelationCascade;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Random\Engine\Mt19937;
use Random\Randomizer;

// ── ParentSequenceTest ───────────────────────────────────────────────

/**
 * Random sequences of changes of parent, a side at a time and some to a cart
 * that the same flush inserts. The collections that a line left go on holding
 * it. Each flush writes the parent asked for last, and the next one nothing.
 */
#[CoversClass(ForeignKeySync::class)]
#[CoversClass(RelationCascade::class)]
#[CoversClass(RelationLoader::class)]
#[CoversClass(UnitOfWork::class)]
final class ParentSequenceTest extends ForeignKeyTestCase
{
    private const int FLUSHES = 60;

    private Randomizer $random;

    /** @var non-empty-list<CartFixture> */
    private array $carts;

    #[Test]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    public function eachFlushWritesTheParentAskedForLast(int $seed): void
    {
        $this->random = new Randomizer(new Mt19937($seed));
        $this->carts  = array_map($this->cart(...), [1, 2, 3]);
        $lines        = [$this->line(10), $this->line(20), $this->line(30)];
        $parents      = [$this->carts[0], $this->carts[1], null];
        $steps        = [];
        for ($flush = 1; $flush <= self::FLUSHES; ++$flush) {
            foreach ($lines as $i => $line) {
                [$way, $parents[$i]] = $this->change($line, $parents[$i]);
                $steps[] = "{$line->sku}: {$way}";
            }
            $this->flushOnce();
            self::assertSame(
                array_map(static fn(?CartFixture $cart): ?int => $cart?->id, $parents),
                array_map(fn(CartLineFixture $line): mixed => $this->cartOf($line->id), $lines),
                "seed {$seed}, flush {$flush}, after " . implode(', ', array_slice($steps, -12)),
            );
        }
    }

    /**
     * One change to the line, or none: what was so already is no change.
     *
     * @return array{string, CartFixture|null} what was done, and the parent that the line has to have
     */
    private function change(CartLineFixture $line, ?CartFixture $parent): array
    {
        $cart = $this->anyCart();
        $way  = $this->pick(['key', 'no key', 'reference', 'no reference', 'collection', 'key and collection', 'let go, then key', 'let go by the others', 'nothing']);
        $done = match ($way) {
            'key'                  => isset($cart->id) && $this->giveKey($line, $cart->id),
            'no key'               => $this->giveKey($line, null),
            'let go, then key'     => isset($cart->id) && $cart !== $parent && $this->letGo($line, $parent) && $this->giveKey($line, $cart->id),
            'reference'            => $line->cart !== $cart && $this->giveReference($line, $cart),
            'no reference'         => $line->cart !== null && $this->giveReference($line, null),
            'collection'           => !self::holds($cart, $line) && $this->giveToCollection($line, $cart),
            'let go by the others' => $this->letGoByTheOthers($line, $parent),
            'key and collection'   => !self::holds($cart, $line) && $cart !== $parent && $this->giveKey($line, null) && $this->giveToCollection($line, $cart),
            default                => false,
        };

        return [$done ? $way : 'nothing', $done ? (str_starts_with($way, 'no ') ? null : $cart) : $parent];
    }

    private function giveKey(CartLineFixture $line, ?int $id): bool
    {
        $line->cartId = $id;

        return true;
    }

    private function giveReference(CartLineFixture $line, ?CartFixture $cart): bool
    {
        $line->cart = $cart;

        return true;
    }

    private function giveToCollection(CartLineFixture $line, CartFixture $cart): bool
    {
        $cart->lines = [...$cart->lines, $line];

        return true;
    }

    private function letGo(CartLineFixture $line, ?CartFixture $parent): bool
    {
        if ($parent === null) {
            return false;
        }
        $parent->lines = array_values(array_filter([...$parent->lines], static fn(CartLineFixture $held): bool => $held !== $line));

        return true;
    }

    /** @return false which is no change of parent */
    private function letGoByTheOthers(CartLineFixture $line, ?CartFixture $parent): bool
    {
        foreach ($this->carts as $cart) {
            if ($cart !== $parent) {
                $this->letGo($line, $cart);
            }
        }

        return false;
    }

    private static function holds(CartFixture $cart, CartLineFixture $line): bool
    {
        return in_array($line, [...$cart->lines], true);
    }

    /** One with a row, or one for the flush to insert. */
    private function anyCart(): CartFixture
    {
        if ($this->random->getInt(0, 2) > 0) {
            return $this->pick($this->carts);
        }
        $cart = new CartFixture('new');
        $this->session->persist($cart);
        $this->carts[] = $cart;

        return $cart;
    }

    /**
     * @template T
     * @param non-empty-list<T> $of
     * @return T
     */
    private function pick(array $of): mixed
    {
        return $of[$this->random->getInt(0, count($of) - 1)];
    }
}
