<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\NoteFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── SilentWriteLossTest ──────────────────────────────────────────────

/** Writes that 8.3.0 lost, doubled or refused while every call reported success or a conflict that did not exist. */
#[CoversClass(Session::class)]
#[CoversClass(UnitOfWork::class)]
final class SilentWriteLossTest extends TestCase
{
    private Connection $connection;
    private Session    $session;

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        foreach ([
            "CREATE TABLE carts (id INTEGER PRIMARY KEY, owner TEXT NOT NULL CHECK (owner <> 'refused'))",
            'CREATE TABLE cart_lines (id INTEGER PRIMARY KEY, cart_id INTEGER NULL, coupon_id INTEGER NULL, sku TEXT NOT NULL)',
            'CREATE TABLE logbooks (id INTEGER PRIMARY KEY, deleted_at TEXT NULL)',
            'CREATE TABLE log_entries (id INTEGER PRIMARY KEY, logbook_id INTEGER NOT NULL, body TEXT NOT NULL, version INTEGER NOT NULL, deleted_at TEXT NULL)',
            "INSERT INTO carts VALUES (1, 'ana')",
            "INSERT INTO cart_lines VALUES (10, 1, NULL, 'A')",
            'INSERT INTO logbooks VALUES (1, NULL)',
            "INSERT INTO log_entries VALUES (1, 1, 'first', 0, NULL), (2, 1, 'second', 0, NULL)",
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

    // ── persist() of what has a row ──────────────────────────────────────

    #[Test]
    public function persistingAReferenceNotReadYetInsertsNothing(): void
    {
        $line = $this->session->getRepository(CartLineFixture::class)->find(10);
        self::assertInstanceOf(CartLineFixture::class, $line);
        self::assertInstanceOf(CartFixture::class, $line->cart);

        $this->session->persist($line->cart);
        $this->session->flush();

        self::assertSame(['ana'], $this->owners());
    }

    #[Test]
    public function aRemovedEntityCanBeInsertedAgainAfterTheFlush(): void
    {
        $this->connection->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT NOT NULL)');
        $note = new NoteFixture(7, 'kept');
        $this->session->persist($note);
        $this->session->flush();
        $this->session->remove($note);
        $this->session->flush();
        self::assertSame([], $this->connection->fetchAll('SELECT id FROM notes'));

        $this->session->persist($note);
        $this->session->flush();

        self::assertSame([['id' => 7, 'body' => 'kept']], $this->connection->fetchAll('SELECT id, body FROM notes'));
    }

    // ── Versions written by the flush itself ─────────────────────────────

    #[Test]
    public function aCascadedSoftDeleteOfVersionedChildrenIsNoConflictForTheNextFlush(): void
    {
        $logbook = $this->logbookWithEntries();
        $entries = [...$logbook->entries];
        $this->session->remove($logbook);
        $this->session->flush();
        self::assertSame([1, 1], $this->versions());

        $this->session->persist(new CartFixture('next'));
        $this->session->flush();
        self::assertSame([1, 1], $this->versions(), 'the deletion is not written twice');
        self::assertSame(['ana', 'next'], $this->owners());

        $entries[0]->body = 'corrected';
        $this->session->flush();
        self::assertSame([2, 1], $this->versions(), 'a later change to a child is still written');
    }

    #[Test]
    public function aChildChangedOrRemovedInTheSameFlushIsNoConflictEither(): void
    {
        $logbook = $this->logbookWithEntries();
        [$first, $second] = [...$logbook->entries];
        $first->body = 'corrected';
        $this->session->remove($second);
        $this->session->remove($logbook);
        $this->session->flush();

        self::assertSame([2, 1], $this->versions(), 'the change and the deletion; the deletion once');
        self::assertSame([], $this->connection->fetchAll('SELECT id FROM log_entries WHERE deleted_at IS NULL'));
    }

    private function cart(int $id): CartFixture
    {
        $cart = $this->session->getRepository(CartFixture::class)->find($id);
        self::assertInstanceOf(CartFixture::class, $cart);

        return $cart;
    }

    private function logbookWithEntries(): LogbookFixture
    {
        $logbook = $this->session->getRepository(LogbookFixture::class)->find(1);
        self::assertInstanceOf(LogbookFixture::class, $logbook);
        $this->session->loadRelations([$logbook], ['entries']);

        return $logbook;
    }

    /** @return list<mixed> */
    private function owners(): array
    {
        return array_column($this->connection->fetchAll('SELECT owner FROM carts ORDER BY id'), 'owner');
    }

    /** @return list<mixed> */
    private function versions(): array
    {
        return array_column($this->connection->fetchAll('SELECT version FROM log_entries ORDER BY id'), 'version');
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
