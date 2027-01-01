<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── SilentWriteLossTest ──────────────────────────────────────────────

/** Writes that 8.3.0 lost, doubled or refused while every call reported success or a conflict that did not exist. */
#[CoversClass(Session::class)]
final class SilentWriteLossTest extends TestCase
{
    private Connection $connection;
    private Session    $session;

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        foreach ([
            "CREATE TABLE carts (id INTEGER PRIMARY KEY, owner TEXT NOT NULL CHECK (owner <> 'refused'))",
            "INSERT INTO carts VALUES (1, 'ana')",
        ] as $sql) {
            $this->connection->execute($sql);
        }
        $this->session = SessionFactory::create($this->connection);
    }

    // ── A nested transactional() that fails ──────────────────────────────

    #[Test]
    #[TestWith(['refused'], 'the database refuses it')]
    #[TestWith([null], 'the step itself throws')]
    public function theWorkAroundANestedStepThatFailsIsCommitted(?string $owner): void
    {
        $result = $this->session->transactional(function (Session $session) use ($owner): string {
            $this->cart(1)->owner = 'bia';
            $session->persist(new CartFixture('caio'));
            self::assertInstanceOf(\Throwable::class, self::failureOf(static fn() => $session->transactional(static function (Session $session) use ($owner): void {
                $session->persist(new CartFixture('of the step'));
                $session->persist(new CartFixture($owner ?? throw new \DomainException('not today')));
            })));
            $session->persist(new CartFixture('after'));

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(['bia', 'caio', 'after'], $this->owners(), 'only the step is undone');
    }

    #[Test]
    public function workThatCannotBeWrittenBeforeTheStepFailsTheEnclosingTransaction(): void
    {
        $inner = null;
        $ran = false;
        $step = static function () use (&$ran): void {
            $ran = true;
        };
        $work = function (Session $session) use (&$inner, $step): void {
            $session->persist(new CartFixture('refused'));
            $inner = self::failureOf(static fn() => $session->transactional($step));
            $session->persist(new CartFixture('after'));
        };
        $outer = self::failureOf(fn() => $this->session->transactional($work));

        self::assertFalse($ran, 'the step does not begin');
        self::assertInstanceOf(QueryException::class, $inner);
        self::assertSame($inner, $outer, 'a commit would report work that was lost');
        self::assertSame(['ana'], $this->owners());

        $this->session->transactional(static fn(Session $session) => $session->persist(new CartFixture('next')));
        self::assertSame(['ana', 'next'], $this->owners(), 'the next transaction is not affected');
    }

    #[Test]
    public function aResetForTheNextRequestForgetsTheLostWork(): void
    {
        $this->connection->beginTransaction();
        $this->session->persist(new CartFixture('refused'));
        self::assertInstanceOf(QueryException::class, self::failureOf(fn() => $this->session->transactional(static fn() => null)));
        $this->session->resetForRequest();

        $this->session->transactional(static fn(Session $session) => $session->persist(new CartFixture('next')));

        self::assertSame(['ana', 'next'], $this->owners());
    }

    private function cart(int $id): CartFixture
    {
        $cart = $this->session->getRepository(CartFixture::class)->find($id);
        self::assertInstanceOf(CartFixture::class, $cart);

        return $cart;
    }

    /** @return list<mixed> */
    private function owners(): array
    {
        return array_column($this->connection->fetchAll('SELECT owner FROM carts ORDER BY id'), 'owner');
    }

    /** @param \Closure(): mixed $work */
    private static function failureOf(\Closure $work): ?\Throwable
    {
        try {
            $work();
        } catch (\Throwable $failure) {
            return $failure;
        }

        return null;
    }
}
