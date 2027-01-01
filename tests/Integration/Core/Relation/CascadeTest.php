<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\UnitOfWork\EntityState;
use KaririCode\ORM\Exception\NewEntityNotPersistedException;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CouponFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── CascadeTest ──────────────────────────────────────────────────────

/**
 * #[Relation(cascade)] on SQLite with foreign keys enforced: persist and
 * remove carry over, foreign keys follow the references, and parents are
 * inserted before and deleted after the rows that point at them
 * (SPEC-001 §8.4).
 */
final class CascadeTest extends TestCase
{
    private Connection $connection;
    private Session    $session;

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        foreach ([
            'PRAGMA foreign_keys = ON',
            'CREATE TABLE carts (id INTEGER PRIMARY KEY AUTOINCREMENT, owner TEXT NOT NULL)',
            'CREATE TABLE coupons (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL)',
            'CREATE TABLE cart_lines (id INTEGER PRIMARY KEY AUTOINCREMENT, cart_id INTEGER NULL REFERENCES carts (id), coupon_id INTEGER NULL REFERENCES coupons (id), sku TEXT NOT NULL)',
        ] as $sql) {
            $this->connection->execute($sql);
        }
        $this->session = SessionFactory::create($this->connection);
    }

    #[Test]
    public function persistCarriesOverToNewLinesWhichTakeTheCartsId(): void
    {
        $cart        = new CartFixture('ana');
        $second      = new CartLineFixture('A-2');
        $cart->lines = [new CartLineFixture('A-1'), $second];

        $this->session->persist($cart);
        $this->session->flush();

        self::assertSame([['sku' => 'A-1', 'cart_id' => $cart->id], ['sku' => 'A-2', 'cart_id' => $cart->id]], $this->lines());
        self::assertSame(EntityState::Managed, $this->session->stateOf($second));
    }

    #[Test]
    public function aLineAddedToALoadedCartIsInsertedAtTheNextFlush(): void
    {
        $this->connection->execute("INSERT INTO carts (owner) VALUES ('bia')");
        $cart = $this->session->getRepository(CartFixture::class)->find(1);
        self::assertInstanceOf(CartFixture::class, $cart);

        $lines   = $cart->lines;
        self::assertInstanceOf(\ArrayAccess::class, $lines);
        $lines[] = new CartLineFixture('B-1');
        $this->session->flush();

        self::assertSame([['sku' => 'B-1', 'cart_id' => 1]], $this->lines());
    }

    #[Test]
    public function aCascadedReferenceIsInsertedFirstAndGivesItsId(): void
    {
        $line         = new CartLineFixture('C-1');
        $coupon       = new CouponFixture('WELCOME');
        $line->coupon = $coupon;

        $this->session->persist($line);
        $this->session->flush();

        self::assertSame($coupon->id, $line->couponId);
        self::assertSame(1, filter_var($this->connection->fetchOne('SELECT COUNT(*) AS n FROM coupons')['n'] ?? null, FILTER_VALIDATE_INT));
    }

    #[Test]
    public function aReassignedReferenceMovesTheForeignKey(): void
    {
        $this->connection->execute("INSERT INTO carts (owner) VALUES ('ana'), ('bia')");
        $this->connection->execute("INSERT INTO cart_lines (cart_id, sku) VALUES (1, 'M-1')");
        $line = $this->session->getRepository(CartLineFixture::class)->find(1);
        $bia  = $this->session->getRepository(CartFixture::class)->find(2);
        self::assertInstanceOf(CartLineFixture::class, $line);
        self::assertInstanceOf(CartFixture::class, $bia);

        $line->cart = $bia;
        $this->session->flush();

        self::assertSame([['sku' => 'M-1', 'cart_id' => 2]], $this->lines());
    }

    #[Test]
    public function removeCarriesOverToTheLinesAndDeletesThemFirst(): void
    {
        $this->connection->execute("INSERT INTO carts (owner) VALUES ('ana')");
        $this->connection->execute("INSERT INTO cart_lines (cart_id, sku) VALUES (1, 'R-1'), (1, 'R-2')");
        $cart = $this->session->getRepository(CartFixture::class)->find(1);
        self::assertInstanceOf(CartFixture::class, $cart);

        $this->session->remove($cart);
        $this->session->flush();

        self::assertSame([], $this->lines(), 'the lazy lines were loaded and removed');
        self::assertNull($this->connection->fetchOne('SELECT id FROM carts WHERE id = 1'));
    }

    #[Test]
    public function aNewEntityBehindARelationThatDoesNotCascadeIsRefused(): void
    {
        $line       = new CartLineFixture('X-1');
        $line->cart = new CartFixture('nobody');
        $this->session->persist($line);

        $this->expectException(NewEntityNotPersistedException::class);
        $this->expectExceptionCode(5347);

        $this->session->flush();
    }

    /** @return list<array{sku: mixed, cart_id: mixed}> */
    private function lines(): array
    {
        return array_map(
            static fn(array $row): array => ['sku' => $row['sku'], 'cart_id' => filter_var($row['cart_id'], FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)],
            $this->connection->fetchAll('SELECT sku, cart_id FROM cart_lines ORDER BY id'),
        );
    }

    // ── A removal taken back ─────────────────────────────────────────────

    /** @return iterable<string, array{\Closure(Session, CartFixture): void}> */
    public static function callsThatKeepTheCart(): iterable
    {
        yield 'persist()' => [static fn(Session $session, CartFixture $cart) => $session->persist($cart)];
        yield 'save()' => [static fn(Session $session, CartFixture $cart) => $session->getRepository(CartFixture::class)->save($cart)];
    }

    /** With save() the flush updated the cart and then deleted it, and with persist() it failed with a duplicate key. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('callsThatKeepTheCart')]
    public function theLastCallDecidesSoARemovalIsTakenBackWithItsCascade(\Closure $keep): void
    {
        $cart = $this->storedCart();
        $this->session->remove($cart);
        self::assertCount(3, $this->session->pendingChanges()['deletes'], 'the cart and its two lines');
        $cart->owner = 'Rui';

        $keep($this->session, $cart);

        self::assertSame(EntityState::Managed, $this->session->stateOf($cart));
        self::assertSame([[], []], [$this->session->pendingChanges()['inserts'], $this->session->pendingChanges()['deletes']]);
        $this->session->flush();
        self::assertSame([['id' => $cart->id, 'owner' => 'Rui']], $this->connection->fetchAll('SELECT id, owner FROM carts'));
        self::assertCount(2, $this->connection->fetchAll('SELECT id FROM cart_lines'));
    }

    #[Test]
    public function aLineRemovedByNameStaysRemovedWhenTheCartIsKept(): void
    {
        $cart = $this->storedCart();
        [$first, $second] = [...$cart->lines];
        $this->session->remove($cart);
        $this->session->remove($first);

        $this->session->getRepository(CartFixture::class)->save($cart);

        self::assertSame([EntityState::Removed, EntityState::Managed], [$this->session->stateOf($first), $this->session->stateOf($second)]);
        $this->session->flush();
        self::assertCount(1, $this->connection->fetchAll('SELECT id FROM cart_lines'));
    }

    #[Test]
    public function aNewEntityThatIsRemovedAndKeptIsInsertedOnce(): void
    {
        $cart = new CartFixture('Ana');
        $cart->lines = [new CartLineFixture('A1')];
        $this->session->persist($cart);
        $this->session->remove($cart);

        $this->session->persist($cart);
        $this->session->flush();

        self::assertCount(1, $this->connection->fetchAll('SELECT id FROM carts'));
        self::assertCount(1, $this->connection->fetchAll('SELECT id FROM cart_lines WHERE cart_id = :cart', ['cart' => $cart->id]));
    }

    #[Test]
    public function aRemovalThatIsNotTakenBackStillHappensOnce(): void
    {
        $cart = $this->storedCart();
        $this->session->remove($cart);
        $this->session->persist($cart);
        $this->session->remove($cart);
        $this->session->flush();

        self::assertSame([[], []], [$this->connection->fetchAll('SELECT id FROM carts'), $this->connection->fetchAll('SELECT id FROM cart_lines')]);
        self::assertSame(EntityState::Detached, $this->session->stateOf($cart));
    }

    /** It was inserted again, which ended in a duplicate key. */
    #[Test]
    public function persistOfAnEntityWithARowInsertsNothing(): void
    {
        $cart = $this->storedCart();

        $this->session->persist($cart);
        $this->session->flush();

        self::assertCount(1, $this->connection->fetchAll('SELECT id FROM carts'));
    }

    private function storedCart(): CartFixture
    {
        $cart = new CartFixture('Ana');
        $cart->lines = [new CartLineFixture('A1'), new CartLineFixture('B2')];
        $this->session->persist($cart);
        $this->session->flush();

        return $cart;
    }

    /** save() of an entity that was never read only tracks it: persist() still inserts it. */
    #[Test]
    public function persistInsertsAnEntityThatTheSessionOnlyTracks(): void
    {
        $cart = new CartFixture('Ana');
        $this->session->remove($cart);

        $this->session->persist($cart);
        $this->session->flush();

        self::assertSame([['owner' => 'Ana']], $this->connection->fetchAll('SELECT owner FROM carts'));
    }
}
