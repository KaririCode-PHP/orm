<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Provider;

use KaririCode\ORM\Core\Behavior\UserContext;
use KaririCode\ORM\Core\Bulk\BulkOperator;
use KaririCode\ORM\Core\Cache\EntityCache;
use KaririCode\ORM\Core\Cache\NullCache;
use KaririCode\ORM\Core\Cache\SharedEntityCache;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Core\Logging\OrmTelemetry;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Session as SessionContract;
use KaririCode\ORM\Exception\ConnectionException;
use KaririCode\ORM\Exception\ServiceBindingException;
use KaririCode\ORM\Provider\OrmServiceProvider;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Behavior\Fixture\InvoiceFixture;
use KaririCode\ORM\Tests\Integration\Core\Behavior\Fixture\SignedInUser;
use KaririCode\ORM\Tests\Integration\EndToEnd\Fixture\ArticleFixture;
use KaririCode\ORM\Tests\Support\ArrayContainer;
use KaririCode\ORM\Tests\Support\ArraySimpleCache;
use KaririCode\ORM\Tests\Support\FrozenClock;
use KaririCode\ORM\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

// ── OrmServiceProviderTest ───────────────────────────────────────────

/** The ORM wired into a BindableContainer, with the PSR services it finds there (ADR-020). */
final class OrmServiceProviderTest extends TestCase
{
    #[Test]
    public function theSessionIsWiredAndWorks(): void
    {
        $container = $this->container();

        $session = $container->get(Session::class);
        self::assertInstanceOf(Session::class, $session);
        self::assertSame($session, $container->get(SessionContract::class));
        self::assertSame($session, $container->get(Session::class), 'a singleton');
        self::assertInstanceOf(NullCache::class, $container->get(EntityCache::class));
        self::assertInstanceOf(BulkOperator::class, $container->get(BulkOperator::class));
        foreach ([ConnectionConfig::class, DatabaseConnection::class, EntityCache::class, BulkOperator::class, \KaririCode\ORM\Core\UnitOfWork\UnitOfWork::class, \KaririCode\ORM\Core\Repository\RepositoryFactory::class, \KaririCode\ORM\Core\Relation\RelationLoader::class, \KaririCode\ORM\Core\Identity\IdentityMap::class, \KaririCode\ORM\Core\Mapping\MetadataRegistry::class, \KaririCode\ORM\Core\Hydration\ReadonlyHydrator::class, \KaririCode\ORM\Core\Tenancy\TenantContext::class, \KaririCode\ORM\Core\Behavior\BehaviorRegistry::class, \KaririCode\ORM\Core\Connection\Connection::class, SessionContract::class] as $id) {
            self::assertSame($container->get($id), $container->get($id), "{$id} is a singleton");
        }

        $article = $this->persistArticle($container, $session);
        self::assertSame('Hello', $session->getRepository(ArticleFixture::class)->find($article->id)?->title);
    }

    #[Test]
    public function thePsrServicesOfTheContainerAreUsed(): void
    {
        $container = $this->container();
        $clock     = new FrozenClock('2026-12-06 18:00:00');
        $logger    = new RecordingLogger();
        $container->instance(ClockInterface::class, $clock);
        $container->instance(OrmTelemetry::class, new OrmTelemetry());
        $container->instance(LoggerInterface::class, $logger);
        $container->instance(CacheInterface::class, new ArraySimpleCache());

        $session = $container->get(Session::class);
        self::assertInstanceOf(Session::class, $session);
        $article = $this->persistArticle($container, $session);

        self::assertEquals($clock->now(), $article->createdAt, 'TimestampableBehavior runs on the PSR-20 clock');
        $statements = array_filter(array_map(static fn(array $record): mixed => $record['context']['sql'] ?? null, $logger->records), is_string(...));
        self::assertNotSame([], array_filter($statements, static fn(string $sql): bool => str_contains($sql, 'INSERT INTO articles')), 'statements reach the PSR-3 logger');
        self::assertInstanceOf(SharedEntityCache::class, $container->get(EntityCache::class));
    }

    #[Test]
    public function theUserContextOfTheContainerNamesTheAuthor(): void
    {
        $container = $this->container();
        $container->instance(UserContext::class, new SignedInUser('ana'));
        $connection = $container->get(DatabaseConnection::class);
        $session    = $container->get(Session::class);
        self::assertInstanceOf(DatabaseConnection::class, $connection);
        self::assertInstanceOf(Session::class, $session);
        $connection->execute('CREATE TABLE bl_invoices (id INTEGER PRIMARY KEY, total TEXT NOT NULL, author TEXT NULL, updated_by TEXT NULL)');
        $session->persist(new InvoiceFixture(1, '10.00'));
        $session->flush();

        self::assertSame(['author' => 'ana'], $connection->fetchOne('SELECT author FROM bl_invoices'));
    }

    #[Test]
    public function theOrmsQueryLoggerWinsOverAPsrLogger(): void
    {
        $container = $this->container();
        $queries   = new \KaririCode\ORM\Core\Logging\InMemoryQueryLogger();
        $logger    = new RecordingLogger();
        $container->instance(\KaririCode\ORM\Contract\QueryLogger::class, $queries);
        $container->instance(LoggerInterface::class, $logger);

        $connection = $container->get(DatabaseConnection::class);
        self::assertInstanceOf(DatabaseConnection::class, $connection);
        $connection->execute('CREATE TABLE t (id INTEGER)');

        self::assertGreaterThan(0, $queries->count());
        self::assertSame([], $logger->records);
    }

    #[Test]
    public function configuredTelemetryStillReceivesQueries(): void
    {
        $container = $this->container();
        $events = [];
        $container->instance(OrmTelemetry::class, new OrmTelemetry(static function (string $operation, float $durationMs) use (&$events): void {
            $events[] = [$operation, $durationMs];
        }));

        $connection = $container->get(DatabaseConnection::class);
        self::assertInstanceOf(DatabaseConnection::class, $connection);
        $connection->execute('CREATE TABLE t (id INTEGER)');

        self::assertSame('db.query', $events[0][0] ?? null);
    }

    #[Test]
    public function theFirstQueryOpensTheConnection(): void
    {
        $directory = sys_get_temp_dir() . '/orm-provider-' . bin2hex(random_bytes(6));
        $container = new ArrayContainer();
        (new OrmServiceProvider(static fn(): ConnectionConfig => new ConnectionConfig(dsn: "sqlite:{$directory}/app.sqlite", username: '', password: '')))->register($container);

        $connection = $container->get(DatabaseConnection::class);
        self::assertInstanceOf(DatabaseConnection::class, $connection);
        self::assertInstanceOf(Session::class, $container->get(Session::class), 'a service that needs the connection does not open it');

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $connection->fetchAll('SELECT 1 AS one');
                self::fail('Expected the query to fail while the database is away.');
            } catch (ConnectionException) {
                self::assertDirectoryDoesNotExist($directory);
            }
        }

        mkdir($directory);

        try {
            self::assertSame([['one' => 1]], $connection->fetchAll('SELECT 1 AS one'));
            self::assertSame($connection, $container->get(DatabaseConnection::class));
        } finally {
            unlink($directory . '/app.sqlite');
            rmdir($directory);
        }
    }

    #[Test]
    public function aBindingOfTheWrongTypeIsRefused(): void
    {
        $container = new ArrayContainer();
        // @phpstan-ignore argument.type (a closure of the wrong type, on purpose)
        (new OrmServiceProvider(static fn(): \stdClass => new \stdClass()))->register($container);

        $this->expectException(ServiceBindingException::class);
        $this->expectExceptionCode(5361);
        $container->get(DatabaseConnection::class);
    }

    private function container(): ArrayContainer
    {
        $container = new ArrayContainer();
        (new OrmServiceProvider(static fn(): ConnectionConfig => new ConnectionConfig('sqlite::memory:', '', '')))->register($container);

        return $container;
    }

    private function persistArticle(ArrayContainer $container, Session $session): ArticleFixture
    {
        $connection = $container->get(DatabaseConnection::class);
        self::assertInstanceOf(DatabaseConnection::class, $connection);
        $connection->execute('CREATE TABLE articles (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, status TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 0, created_at TEXT NULL, updated_at TEXT NULL, deleted_at TEXT NULL)');

        $article = new ArticleFixture('Hello', 'draft');
        $session->persist($article);
        $session->flush();

        return $article;
    }
}
