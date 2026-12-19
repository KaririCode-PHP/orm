<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance;

use KaririCode\ORM\Exception\UnknownDiscriminatorValueException;
use KaririCode\ORM\Core\Bulk\BulkOperator;
use KaririCode\ORM\Core\Cache\SecondLevelCache;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\EntityNotFoundException;
use KaririCode\ORM\Exception\MappingException;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Migration\Migration;
use KaririCode\ORM\Core\Migration\MigrationGenerator;
use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Core\Schema\Dialect\SqliteDialect;
use KaririCode\ORM\Core\Schema\SchemaComparator;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\CardPaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\CustomerFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\DeepVaultFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\DraftPaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\InstantPixPaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\PaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\PixPaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\PlainChildFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\PlainSecretFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\RefundFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\SoftCardPaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\StrayMapFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\TabledCardPaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\UnmappedPaymentFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use KaririCode\ORM\Core\Query\SqlFragment;
use KaririCode\ORM\Core\Query\UnsafeQueryRule;
use KaririCode\ORM\Core\Specification\RawFragmentSpecification;
use KaririCode\ORM\Exception\UnsafeQueryException;

// ── SingleTableInheritanceTest ───────────────────────────────────────

/**
 * Single Table Inheritance with #[Discriminator]: one table, a row hydrated
 * as the class its kind names, a class selecting its own and its
 * subclasses' kinds on every read path, the kind written on insert, one
 * instance per row, the root's table-level options shared (SPEC-001 §3.4).
 */
final class SingleTableInheritanceTest extends TestCase
{
    private Connection $connection;
    private Session    $session;

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        foreach ([
            'CREATE TABLE payments (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, amount INTEGER NOT NULL, customer_id INTEGER NULL, deleted_at TEXT NULL, card_last4 TEXT NULL, card_brand TEXT NULL, pix_key TEXT NULL)',
            "INSERT INTO payments (kind, amount, customer_id, card_last4, pix_key) VALUES ('card', 100, 1, '4242', NULL), ('pix', 200, 1, NULL, 'ana@pix'), ('pix_instant', 300, 1, NULL, 'bia@pix')",
            'CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
            "INSERT INTO customers (id, name) VALUES (1, 'Ana')",
            'CREATE TABLE favorites (customer_id INTEGER NOT NULL, payment_id INTEGER NOT NULL)',
            'INSERT INTO favorites (customer_id, payment_id) VALUES (1, 1), (1, 2)',
            'CREATE TABLE refunds (id INTEGER PRIMARY KEY, payment_id INTEGER NULL, card_id INTEGER NULL, pix_id INTEGER NULL)',
            'INSERT INTO refunds (id, payment_id, card_id, pix_id) VALUES (1, 2, 1, 3), (2, 1, 2, NULL)',
            'CREATE TABLE card_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, entity_class TEXT NOT NULL, entity_id TEXT NOT NULL, actor_id TEXT NULL, changes TEXT NOT NULL, created_at TEXT NOT NULL)',
            'CREATE TABLE payment_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, entity_class TEXT NOT NULL, entity_id TEXT NOT NULL, actor_id TEXT NULL, changes TEXT NOT NULL, created_at TEXT NOT NULL)',
        ] as $sql) {
            $this->connection->execute($sql);
        }
        $this->session = SessionFactory::create($this->connection);
    }

    #[Test]
    public function lookaheadDoesNotResolveTheNextDiscriminator(): void
    {
        $repo = $this->session->getRepository(PaymentFixture::class);
        $first = $repo->paginate(null, 1);
        self::assertInstanceOf(CardPaymentFixture::class, $first->items[0]);
        self::assertTrue($first->hasMore);
        $this->connection->execute("UPDATE payments SET kind = 'card' WHERE id = 2");
        $next = $repo->paginate(null, 1, $first->nextCursor);
        self::assertInstanceOf(CardPaymentFixture::class, $next->items[0]);
        self::assertSame(2, $next->items[0]->id);
    }

    #[Test]
    public function aRowIsHydratedAsTheClassItsKindNames(): void
    {
        $payments = $this->session->getRepository(PaymentFixture::class)->findAll();

        self::assertSame([CardPaymentFixture::class, PixPaymentFixture::class, InstantPixPaymentFixture::class], array_map(static fn(PaymentFixture $p): string => $p::class, $payments));
        self::assertInstanceOf(CardPaymentFixture::class, $payments[0]);
        self::assertSame('4242', $payments[0]->last4);
        self::assertInstanceOf(PixPaymentFixture::class, $payments[1]);
        self::assertSame('ana@pix', $payments[1]->pixKey);

        $repository = $this->session->getRepository(PixPaymentFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $repository);
        self::assertSame([PixPaymentFixture::class, InstantPixPaymentFixture::class], array_map(static fn(object $p): string => $p::class, iterator_to_array($repository->stream(), false)), 'stream() too');
    }

    #[Test]
    public function aQueryForASubclassSelectsItsOwnAndItsSubclassesRows(): void
    {
        $pix = $this->session->getRepository(PixPaymentFixture::class)->findAll();

        self::assertSame([200, 300], array_map(static fn(PixPaymentFixture $p): int => $p->amount, $pix));
        self::assertSame(2, $this->session->getRepository(PixPaymentFixture::class)->count());
        self::assertNull($this->session->getRepository(CardPaymentFixture::class)->find(2), 'row 2 is a pix');
        self::assertSame([], $this->session->getRepository(DraftPaymentFixture::class)->findAll(), 'an abstract class without mapped subclasses has no rows');
    }

    #[Test]
    public function aSpecificationThatStartsWithOrCannotLeaveTheScopeOfARepository(): void
    {
        $pix = $this->session->getRepository(PixPaymentFixture::class);

        try {
            $pix->count(new RawFragmentSpecification(SqlFragment::of('OR 1 = 1')));
            self::fail('A leading OR must not reach the WHERE clause.');
        } catch (UnsafeQueryException $refused) {
            self::assertSame(UnsafeQueryRule::ScopeWideningSpecification, $refused->rule);
        }
        self::assertSame(2, $pix->count());
    }

    #[Test]
    public function oneInstancePerRowWhicheverClassFindsIt(): void
    {
        $asPayment = $this->session->getRepository(PaymentFixture::class)->find(1);
        $asCard    = $this->session->getRepository(CardPaymentFixture::class)->find(1);

        self::assertInstanceOf(CardPaymentFixture::class, $asCard);
        self::assertSame($asPayment, $asCard);
        self::assertNull($this->session->getRepository(PixPaymentFixture::class)->find(1), 'and the IdentityMap does not answer for another class');
    }

    #[Test]
    public function insertWritesTheKindOfTheClass(): void
    {
        $card        = new CardPaymentFixture(50);
        $card->last4 = '1881';
        $card->rebrand('elo');
        $this->session->persist($card);
        $this->session->flush();

        self::assertSame(['kind' => 'card', 'card_last4' => '1881', 'card_brand' => 'elo'], $this->connection->fetchOne('SELECT kind, card_last4, card_brand FROM payments WHERE id = :id', ['id' => $card->id]));
        self::assertSame('elo', SessionFactory::create($this->connection)->getRepository(CardPaymentFixture::class)->find($card->id)?->brand(), 'its private column read back');

        $bulk           = new BulkOperator($this->connection, new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry()));
        $instant        = new InstantPixPaymentFixture(70);
        $instant->pixKey = 'cid@pix';
        $bulk->insert([$instant]);
        $bulk->upsert([new PixPaymentFixture(80)], conflictColumns: ['id']);

        self::assertSame(
            [['kind' => 'pix_instant', 'amount' => 70], ['kind' => 'pix', 'amount' => 80]],
            $this->connection->fetchAll('SELECT kind, amount FROM payments WHERE amount IN (70, 80) ORDER BY amount'),
            'BulkOperator writes it too',
        );
    }

    #[Test]
    public function aRowOfAKindTheMapLacksIsNeverSelected(): void
    {
        $this->connection->execute("INSERT INTO payments (id, kind, amount) VALUES (4, 'boleto', 400)");
        $payments = $this->session->getRepository(PaymentFixture::class);

        self::assertCount(3, $payments->findAll(), 'as with Doctrine, the root selects the kinds of its map');
        self::assertSame(3, $payments->count());
        self::assertNull($payments->find(4));

        $metadata = new MetadataRegistry(new AttributeReader());
        $this->expectException(UnknownDiscriminatorValueException::class);
        $this->expectExceptionCode(5349);
        $metadata->forRow($metadata->get(PaymentFixture::class), ['id' => 4, 'kind' => 'boleto', 'amount' => 400]);
    }

    #[Test]
    public function relationsToASubclassSelectItsKindsOnly(): void
    {
        $customer = $this->session->getRepository(CustomerFixture::class)->find(1);
        self::assertInstanceOf(CustomerFixture::class, $customer);

        $this->session->loadRelations([$customer], ['pixPayments', 'favoriteCards']);

        self::assertSame([200, 300], array_map(static fn(PixPaymentFixture $p): int => $p->amount, $customer->pixPayments), 'not the card of the same customer');
        self::assertSame([100], array_map(static fn(CardPaymentFixture $p): int => $p->amount, $customer->favoriteCards), 'not the pix the pivot also links');
    }

    #[Test]
    public function aBelongsToARootWithSubclassesLoadsWithTheEntityAndOneToALeafIsAGhost(): void
    {
        $refund = $this->session->getRepository(RefundFixture::class)->find(1);
        self::assertInstanceOf(RefundFixture::class, $refund);

        self::assertInstanceOf(PixPaymentFixture::class, $refund->payment);
        self::assertFalse((new \ReflectionClass($refund->payment))->isUninitializedLazyObject($refund->payment), 'loaded with the refund: its class is known once the row is read');
        self::assertInstanceOf(InstantPixPaymentFixture::class, $refund->pix, 'PixPaymentFixture has a subclass, whose row this is');
        self::assertInstanceOf(CardPaymentFixture::class, $refund->card);
        self::assertTrue((new \ReflectionClass($refund->card))->isUninitializedLazyObject($refund->card));
        self::assertSame('4242', $refund->card->last4);
    }

    #[Test]
    public function aGhostIsNotFilledFromARowOfAnotherKind(): void
    {
        $refund = $this->session->getRepository(RefundFixture::class)->find(2);
        self::assertInstanceOf(RefundFixture::class, $refund);
        self::assertInstanceOf(CardPaymentFixture::class, $refund->card, 'card_id 2 is a pix row, which the ghost does not know yet');

        $this->expectException(EntityNotFoundException::class);
        self::assertNotNull($refund->card->last4, 'never reached: the read throws');
    }

    #[Test]
    public function noReferenceToARowTheIdentityMapHoldsAsAnotherClass(): void
    {
        self::assertInstanceOf(PixPaymentFixture::class, $this->session->getRepository(PaymentFixture::class)->find(2));

        $refund = $this->session->getRepository(RefundFixture::class)->find(2);

        self::assertInstanceOf(RefundFixture::class, $refund);
        self::assertNull($refund->card, 'as with Doctrine\'s getReference()');
    }

    #[Test]
    public function aSubclassSharesTheRootsSoftDelete(): void
    {
        $card = $this->session->getRepository(CardPaymentFixture::class)->find(1);
        self::assertInstanceOf(CardPaymentFixture::class, $card);

        $this->session->remove($card);
        $this->session->flush();

        self::assertNotNull($this->connection->fetchOne('SELECT deleted_at FROM payments WHERE id = 1')['deleted_at'] ?? null);
        self::assertSame([2, 3], array_map(static fn(PaymentFixture $p): int => $p->id, $this->session->getRepository(PaymentFixture::class)->findAll()));
        $cards = $this->session->getRepository(CardPaymentFixture::class);
        self::assertSame(0, $cards->count());
        self::assertInstanceOf(AbstractRepository::class, $cards);
        self::assertSame(1, $cards->withTrashed()->count());
    }

    #[Test]
    public function theSchemaToolingBuildsOneTableForTheHierarchy(): void
    {
        $connection = Databases::sqlite();
        $metadata   = new MetadataRegistry(new AttributeReader());
        $diffs      = (new SchemaComparator($connection, $metadata))->diff([CardPaymentFixture::class, PaymentFixture::class, PixPaymentFixture::class]);

        self::assertCount(1, $diffs, 'the subclasses live in the root\'s table');
        $columns = array_map(static fn($change): array => [$change->columnName, $change->toNullable], $diffs[0]->columnChanges);
        sort($columns);
        self::assertSame(
            [['amount', false], ['card_brand', true], ['card_last4', true], ['customer_id', true], ['deleted_at', true], ['id', false], ['kind', false], ['pix_key', true]],
            $columns,
        );
        self::assertCount(1, $diffs[0]->indexesToAdd, 'the subclass\'s index is the table\'s');
        self::assertStringContainsString('pix_key', $diffs[0]->indexesToAdd[0]);

        $directory = sys_get_temp_dir() . '/orm_sti_' . bin2hex(random_bytes(4));
        $path      = (new MigrationGenerator(dialect: new SqliteDialect()))->generate($diffs, $directory, 'KaririCode\\ORM\\Tests\\Generated\\S' . bin2hex(random_bytes(4)));
        require $path;
        preg_match('/^namespace (.+);$/m', (string) file_get_contents($path), $match);
        $class     = ($match[1] ?? '') . '\\' . basename($path, '.php');
        $migration = new $class();
        self::assertInstanceOf(Migration::class, $migration);
        $migration->up($connection);
        unlink($path);
        rmdir($directory);

        self::assertSame([], (new SchemaComparator($connection, $metadata))->diff([PaymentFixture::class]), 'nothing left to change');
    }

    #[Test]
    public function aSubclassTakesTheRootsTableLevelOptionsAndMayAuditApart(): void
    {
        $reader = new AttributeReader();
        $card   = $reader->read(CardPaymentFixture::class);
        $pix    = $reader->read(PixPaymentFixture::class);

        self::assertSame(['payments', 'deleted_at', true, PaymentFixture::class], [$card->table, $card->softDeleteColumn, $card->isCacheable(), $card->identityClass()]);
        self::assertSame('card_audit', $card->auditable?->table);
        self::assertSame('payment_audit', $pix->auditable?->table, 'without its own, the root\'s');
        self::assertContains('card_brand', array_map(static fn($column): string => $column->columnName, $card->columns), 'its own private property, which it sees');

        $plain = $reader->read(PlainChildFixture::class);
        self::assertSame(['plain_children', null, PlainChildFixture::class], [$plain->table, $plain->inheritanceRoot, $plain->identityClass()], 'an entity extending one without #[Discriminator] is an entity of its own');
    }

    #[Test]
    public function theSecondLevelCacheKeysARowByTheRoot(): void
    {
        // The cache finds the regions of classes its registry has read: a subclass brings its root
        $metadata = new MetadataRegistry(new AttributeReader());
        $metadata->get(CardPaymentFixture::class);
        self::assertTrue($metadata->has(PaymentFixture::class));
        $cache   = new SecondLevelCache($metadata);
        $reading = SessionFactory::create(connection: $this->connection, cache: $cache);
        self::assertInstanceOf(CardPaymentFixture::class, $reading->getRepository(PaymentFixture::class)->find(1));
        $this->connection->execute('UPDATE payments SET amount = 101 WHERE id = 1');

        $cached = SessionFactory::create(connection: $this->connection, cache: $cache);
        self::assertNull($cached->getRepository(PixPaymentFixture::class)->find(1), 'a hit of another class');
        self::assertSame(100, $cached->getRepository(CardPaymentFixture::class)->find(1)?->amount, 'the row cached under the root');

        $writing = SessionFactory::create(connection: $this->connection, cache: $cache);
        $card    = $writing->getRepository(CardPaymentFixture::class)->find(1);
        self::assertInstanceOf(CardPaymentFixture::class, $card);
        $card->amount = 102;
        $writing->flush();
        self::assertSame(102, SessionFactory::create(connection: $this->connection, cache: $cache)->getRepository(PaymentFixture::class)->find(1)?->amount, 'the flush evicted it under the root');
        self::assertSame([1, 0], [$this->rowCount('card_audit'), $this->rowCount('payment_audit')], 'the card audits apart');

        $bulk = (new BulkOperator($this->connection, new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry())))->withCache($cache);
        $card->amount = 103;
        $bulk->update([$card], ['amount']);
        self::assertSame(103, SessionFactory::create(connection: $this->connection, cache: $cache)->getRepository(PaymentFixture::class)->find(1)?->amount, 'and so did BulkOperator');
    }

    private function rowCount(string $table): int
    {
        return (int) filter_var($this->connection->fetchOne("SELECT COUNT(*) AS n FROM {$table}")['n'] ?? 0, FILTER_VALIDATE_INT);
    }

    /** @return iterable<string, array{class-string, int, string}> */
    public static function refusedMappings(): iterable
    {
        yield 'a concrete class without a kind'          => [UnmappedPaymentFixture::class, 5206, 'UnmappedPaymentFixture'];
        yield 'a map entry outside the hierarchy'        => [StrayMapFixture::class, 5206, "'customer'"];
        yield 'the root\'s private mapped property'      => [PlainSecretFixture::class, 5350, '$code'];
        yield 'a private mapped property between'        => [DeepVaultFixture::class, 5350, '$pin'];
        yield 'a subclass declaring the table'           => [TabledCardPaymentFixture::class, 5351, '#[Entity]'];
        yield 'a subclass declaring a soft delete'       => [SoftCardPaymentFixture::class, 5351, '#[SoftDeletable]'];
    }

    /** @param class-string $class */
    #[DataProvider('refusedMappings')]
    #[Test]
    public function aHierarchyMappedWronglyIsRefused(string $class, int $code, string $named): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionCode($code);
        $this->expectExceptionMessage($named);

        (new AttributeReader())->read($class);
    }
}
