<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Behavior;

use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Core\Behavior\BlameableBehavior;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Behavior\Fixture\InvoiceFixture;
use KaririCode\ORM\Tests\Integration\Core\Behavior\Fixture\PlainInvoiceFixture;
use KaririCode\ORM\Tests\Integration\Core\Behavior\Fixture\ReceiptOfOneAuthorFixture;
use KaririCode\ORM\Tests\Integration\Core\Behavior\Fixture\SignedInUser;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── BlameableBehaviorTest ────────────────────────────────────────────

/** Whom a row names as its author and as its last editor (SPEC-001 §3.3). */
final class BlameableBehaviorTest extends TestCase
{
    private Connection $connection;
    private SignedInUser $user;
    private Session $session;

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        $this->connection->execute('CREATE TABLE bl_invoices (id INTEGER PRIMARY KEY, total TEXT NOT NULL, author TEXT NULL, updated_by TEXT NULL)');
        $this->connection->execute('CREATE TABLE bl_receipts (id INTEGER PRIMARY KEY, total TEXT NOT NULL, created_by TEXT NULL)');
        $this->user = new SignedInUser('ana');
        $behaviors  = new BehaviorRegistry();
        $behaviors->register(new BlameableBehavior($this->user));
        $this->session = SessionFactory::create($this->connection, $behaviors);
    }

    #[Test]
    public function anInsertNamesTheUserAsAuthorAndEditor(): void
    {
        $this->insert(1);
        $this->user->id = 'bia';
        $this->insert(2);

        self::assertSame(
            [['id' => 1, 'author' => 'ana', 'updated_by' => 'ana'], ['id' => 2, 'author' => 'bia', 'updated_by' => 'bia']],
            $this->rows(),
        );
    }

    #[Test]
    public function anUpdateNamesItsEditorAndKeepsTheAuthor(): void
    {
        $changed = $this->insert(1);
        $this->insert(2);

        $this->user->id = 'bia';
        $changed->total = '20.00';
        $this->session->flush();

        self::assertSame(
            [['id' => 1, 'author' => 'ana', 'updated_by' => 'bia'], ['id' => 2, 'author' => 'ana', 'updated_by' => 'ana']],
            $this->rows(),
        );
        self::assertSame('bia', $changed->updatedBy);
    }

    #[Test]
    public function withoutAUserTheNamesStayAsTheyAre(): void
    {
        $invoice = $this->insert(1);

        $this->user->id = null;
        $invoice->total = '20.00';
        $this->session->flush();
        $this->insert(2);

        self::assertSame(
            [['id' => 1, 'author' => 'ana', 'updated_by' => 'ana'], ['id' => 2, 'author' => null, 'updated_by' => null]],
            $this->rows(),
        );
    }

    #[Test]
    public function anEntityWithoutOneOfThePropertiesKeepsTheOther(): void
    {
        $receipt = new ReceiptOfOneAuthorFixture(1, '10.00');
        $this->session->persist($receipt);
        $this->session->flush();
        $this->user->id = 'bia';
        $receipt->total = '20.00';
        $this->session->flush();

        self::assertSame([['id' => 1, 'total' => '20.00', 'created_by' => 'ana']], $this->connection->fetchAll('SELECT * FROM bl_receipts'));
    }

    #[Test]
    public function anEntityWithoutTheAttributeIsNotStamped(): void
    {
        $invoice = new PlainInvoiceFixture(1, '10.00');
        $this->session->persist($invoice);
        $this->session->flush();
        $invoice->total = '20.00';
        $this->session->flush();

        self::assertSame([['id' => 1, 'author' => null, 'updated_by' => null]], $this->rows());
    }

    private function insert(int $id): InvoiceFixture
    {
        $invoice = new InvoiceFixture($id, '10.00');
        $this->session->persist($invoice);
        $this->session->flush();

        return $invoice;
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return $this->connection->fetchAll('SELECT id, author, updated_by FROM bl_invoices ORDER BY id');
    }
}
