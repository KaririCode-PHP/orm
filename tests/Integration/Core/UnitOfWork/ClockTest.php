<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Core\Behavior\AuditableBehavior;
use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Core\Behavior\TimestampableBehavior;
use KaririCode\ORM\Core\Cache\QueryCache\ArrayQueryCache;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\Repository\RepositoryFactory;
use KaririCode\ORM\Session;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use KaririCode\ORM\Tests\Integration\EndToEnd\Fixture\ArticleFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\NoteFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\FrozenClock;
use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ClockTest ────────────────────────────────────────────────────────

/**
 * One PSR-20 clock gives every instant the ORM stamps: the timestamps, the
 * soft-delete stamp and the audit row, stored as UTC (ADR-020).
 */
final class ClockTest extends TestCase
{
    private Connection  $connection;
    private FrozenClock $clock;
    private Session     $session;

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        foreach ([
            'CREATE TABLE articles (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, status TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 0, created_at TEXT NULL, updated_at TEXT NULL, deleted_at TEXT NULL)',
            'CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT NOT NULL)',
            "INSERT INTO notes (id, body) VALUES (7, 'draft')",
            'CREATE TABLE note_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, entity_class TEXT NOT NULL, entity_id TEXT NOT NULL, actor_id TEXT NULL, changes TEXT NOT NULL, created_at TEXT NOT NULL)',
        ] as $sql) {
            $this->connection->execute($sql);
        }
        // A clock outside UTC: what is stored is the same instant in UTC
        $this->clock   = new FrozenClock('2026-12-06 09:30:00.250000', 'America/Fortaleza');
        $this->session = $this->wire();
    }

    #[Test]
    public function theTimestampsComeFromTheClock(): void
    {
        $article = new ArticleFixture('Hello', 'draft');
        $this->session->persist($article);
        $this->session->flush();

        self::assertEquals($this->clock->now(), $article->createdAt);
        self::assertSame(['created_at' => '2026-12-06 12:30:00.250000', 'updated_at' => '2026-12-06 12:30:00.250000'], $this->connection->fetchOne('SELECT created_at, updated_at FROM articles WHERE id = :id', ['id' => $article->id]));

        $this->clock->advance(60);
        $article->title = 'Hello again';
        $this->session->flush();
        self::assertSame('2026-12-06 12:31:00.250000', $this->connection->fetchOne('SELECT updated_at FROM articles WHERE id = :id', ['id' => $article->id])['updated_at'] ?? null);
    }

    #[Test]
    public function theSoftDeleteStampComesFromTheClock(): void
    {
        $article = new ArticleFixture('Gone', 'draft');
        $this->session->persist($article);
        $this->session->flush();

        $this->session->remove($article);
        $this->session->flush();

        self::assertSame('2026-12-06 12:30:00.250000', $this->connection->fetchOne('SELECT deleted_at FROM articles WHERE id = :id', ['id' => $article->id])['deleted_at'] ?? null);
        self::assertEquals($this->clock->now(), $article->deletedAt, 'the same instant in memory');
    }

    #[Test]
    public function theAuditRowComesFromTheClock(): void
    {
        $note = $this->session->getRepository(NoteFixture::class)->find(7);
        self::assertInstanceOf(NoteFixture::class, $note);

        $note->body = 'final';
        $this->session->flush();

        self::assertSame('2026-12-06 12:30:00.250000', $this->connection->fetchOne('SELECT created_at FROM note_audit')['created_at'] ?? null);
        self::assertSame('2026-12-06 12:30:00.250000', (new AuditableBehavior($this->clock))->buildAuditInsert(
            attribute: new \KaririCode\ORM\Attribute\Auditable(table: 'note_audit', withActor: false),
            meta: (new MetadataRegistry(new AttributeReader()))->get(NoteFixture::class),
            entityId: 7,
            changeMap: ['body' => ['final', 'later']],
            actorId: null,
        )['bindings']['audit_created_at'] ?? null);
    }

    #[Test]
    public function queryCacheEntriesExpireByTheClock(): void
    {
        $cache = new ArrayQueryCache($this->clock);
        $cache->set('k', [['id' => 1]], ttlSeconds: 30);

        $this->clock->advance(30);
        self::assertSame([['id' => 1]], $cache->get('k'), 'still alive at the TTL');
        $this->clock->advance(1);
        self::assertNull($cache->get('k'));

        $cache->set('forever', [['id' => 2]]);
        $cache->set('zero', [['id' => 3]], ttlSeconds: 0);
        $this->clock->advance(86_400);
        self::assertSame([['id' => 2]], $cache->get('forever'), 'no TTL never expires');
        self::assertSame([['id' => 3]], $cache->get('zero'), 'nor does a TTL of 0');
    }

    private function wire(): Session
    {
        $context     = new TenantContext();
        $metadata    = new MetadataRegistry(new AttributeReader());
        $hydrator    = new ReadonlyHydrator(new TypeRegistry());
        $identityMap = new IdentityMap();
        $behaviors   = new BehaviorRegistry();
        $behaviors->register(new TimestampableBehavior($this->clock));

        $uow    = new UnitOfWork($this->connection, $metadata, $identityMap, $hydrator, new SnapshotComparer($hydrator), new OutboxWriter(), $behaviors, clock: $this->clock);
        $loader = (new RelationLoader($metadata, $hydrator, $identityMap, $this->connection))->withUnitOfWork($uow);

        return new Session($this->connection, $uow, $identityMap, new RepositoryFactory(new TenantConnectionFactory($this->connection, $context), $metadata, $hydrator, $identityMap, $uow, $loader), $context, $loader);
    }
}
