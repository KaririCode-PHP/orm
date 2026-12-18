<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation;

use KaririCode\ORM\Exception\NewEntityNotPersistedException;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CouponFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use KaririCode\ORM\Core\UnitOfWork\EntityState;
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
}
