<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Migration\Migration;
use KaririCode\ORM\Core\Migration\MigrationGenerator;
use KaririCode\ORM\Core\Schema\Dialect\DialectResolver;
use KaririCode\ORM\Core\Schema\SchemaComparator;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\CardPaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\InstantPixPaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\PaymentFixture;
use KaririCode\ORM\Tests\Integration\Inheritance\Fixture\PixPaymentFixture;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── SingleTableRoundTripTestCase ─────────────────────────────────────

/**
 * A single-table hierarchy on a real database: the schema tooling builds its
 * one table in the database's DDL, the ORM writes each class's rows with
 * their discriminator value and reads them back as their classes, a
 * subclass selecting its own kinds (SPEC-001 §3.4).
 */
abstract class SingleTableRoundTripTestCase extends TestCase
{
    protected Connection $connection;

    private string $directory = '';

    abstract protected function connect(): Connection;

    protected function setUp(): void
    {
        $this->connection = $this->connect();
        $this->connection->execute('DROP TABLE IF EXISTS payments');
        $this->directory = sys_get_temp_dir() . '/orm_sti_round_trip_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if ($this->directory !== '' && is_dir($this->directory)) {
            foreach (new \GlobIterator($this->directory . '/*.php') as $file) {
                unlink((string) $file);
            }
            rmdir($this->directory);
        }
    }

    #[Test]
    public function aHierarchyRoundTripsThroughItsOneTable(): void
    {
        $metadata = new MetadataRegistry(new AttributeReader());
        $classes  = [CardPaymentFixture::class, PaymentFixture::class, PixPaymentFixture::class, InstantPixPaymentFixture::class];
        $diffs    = (new SchemaComparator($this->connection, $metadata))->diff($classes);
        self::assertCount(1, $diffs, 'one table for the hierarchy');

        $migration = $this->load((new MigrationGenerator(dialect: DialectResolver::forDriver($this->connection->driverName())))->generate($diffs, $this->directory, 'KaririCode\\ORM\\Tests\\Generated\\T' . bin2hex(random_bytes(4))));
        $migration->up($this->connection);
        self::assertSame([], (new SchemaComparator($this->connection, $metadata))->diff($classes), 'nothing left to change');

        $writer      = SessionFactory::create($this->connection);
        $card        = new CardPaymentFixture(100);
        $card->last4 = '4242';
        $card->rebrand('visa');
        $pix         = new PixPaymentFixture(200);
        $pix->pixKey = 'ana@pix';
        foreach ([$card, $pix, new InstantPixPaymentFixture(300)] as $payment) {
            $writer->persist($payment);
        }
        $writer->flush();

        $reader = SessionFactory::create($this->connection);
        self::assertSame(
            [100 => CardPaymentFixture::class, 200 => PixPaymentFixture::class, 300 => InstantPixPaymentFixture::class],
            $this->classesByAmount($reader->getRepository(PaymentFixture::class)->findAll()),
        );
        self::assertSame([200 => PixPaymentFixture::class, 300 => InstantPixPaymentFixture::class], $this->classesByAmount($reader->getRepository(PixPaymentFixture::class)->findAll()));
        self::assertNull($reader->getRepository(CardPaymentFixture::class)->find($pix->id));
        self::assertSame('visa', $reader->getRepository(CardPaymentFixture::class)->find($card->id)?->brand());
        self::assertSame(['kind' => 'pix', 'pix_key' => 'ana@pix'], $this->connection->fetchOne('SELECT kind, pix_key FROM payments WHERE id = :id', ['id' => $pix->id]));

        $migration->down($this->connection);
        self::assertTrue((new SchemaComparator($this->connection, $metadata))->diffEntity($metadata->get(PaymentFixture::class))->isNew, 'down() dropped the table');
    }

    /**
     * @param list<object> $payments
     * @return array<int, class-string>
     */
    private function classesByAmount(array $payments): array
    {
        $classes = [];
        foreach ($payments as $payment) {
            self::assertInstanceOf(PaymentFixture::class, $payment);
            $classes[$payment->amount] = $payment::class;
        }
        ksort($classes);

        return $classes;
    }

    private function load(string $path): Migration
    {
        require $path;
        preg_match('/^namespace (.+);$/m', (string) file_get_contents($path), $match);
        $class     = ($match[1] ?? '') . '\\' . basename($path, '.php');
        $migration = new $class();
        self::assertInstanceOf(Migration::class, $migration);

        return $migration;
    }
}
