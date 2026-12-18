<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation;

use KaririCode\ORM\Exception\UnknownMorphTypeException;
use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Mapping\MorphMap;
use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Core\Relation\LazyCollection;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\Repository\RepositoryFactory;
use KaririCode\ORM\Session;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\PhotoFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\RemarkFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\VideoFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── PolymorphicRelationTest ──────────────────────────────────────────

/**
 * Polymorphic relations through a MorphMap: a remark belongs to a photo or
 * a video as its type column says; each has its remarks; persisting writes
 * the type with the key (SPEC-001 §8.3).
 */
final class PolymorphicRelationTest extends TestCase
{
    private InMemoryQueryLogger $log;
    private Connection          $connection;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = Databases::sqlite($this->log);
        foreach ([
            'CREATE TABLE photos (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)',
            'CREATE TABLE videos (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)',
            'CREATE TABLE remarks (id INTEGER PRIMARY KEY AUTOINCREMENT, remarkable_type TEXT NULL, remarkable_id INTEGER NULL, body TEXT NOT NULL)',
            "INSERT INTO photos (title) VALUES ('Sunset')",
            "INSERT INTO videos (title) VALUES ('Trailer')",
            "INSERT INTO remarks (remarkable_type, remarkable_id, body) VALUES ('photo', 1, 'nice'), ('video', 1, 'loud'), ('photo', 1, 'warm')",
        ] as $sql) {
            $this->connection->execute($sql);
        }
    }

    #[Test]
    public function eagerLoadingGroupsByTypeOneQueryEach(): void
    {
        $session = $this->session();
        $remarks = $session->getRepository(RemarkFixture::class)->findAll();
        $this->log->reset();

        $session->loadRelations($remarks, ['remarkable']);

        self::assertSame([PhotoFixture::class, VideoFixture::class, PhotoFixture::class], array_map(static fn(RemarkFixture $r): string => $r->remarkable !== null ? $r->remarkable::class : '', $remarks));
        self::assertSame($remarks[0]->remarkable, $remarks[2]->remarkable);
        self::assertCount(2, $this->log->all(), 'photos, then videos');
    }

    #[Test]
    public function aLazyReferenceIsAGhostOfTheTypesClass(): void
    {
        $remark = $this->session()->getRepository(RemarkFixture::class)->find(2);
        self::assertInstanceOf(RemarkFixture::class, $remark);
        $video = $remark->remarkable;

        self::assertInstanceOf(VideoFixture::class, $video);
        self::assertTrue((new \ReflectionClass($video))->isUninitializedLazyObject($video));
        self::assertSame('Trailer', $video->title);
    }

    #[Test]
    public function eachSideSeesOnlyItsOwnRemarks(): void
    {
        $photo = $this->session()->getRepository(PhotoFixture::class)->find(1);
        self::assertInstanceOf(PhotoFixture::class, $photo);
        $remarks = $photo->remarks;
        self::assertInstanceOf(LazyCollection::class, $remarks);

        self::assertSame(['nice', 'warm'], array_map(static fn(object $r): string => $r instanceof RemarkFixture ? $r->body : '', $remarks->toList()));
        self::assertStringContainsString('remarkable_type = :__morph_type', $this->log->all()[array_key_last($this->log->all())]['sql'] ?? '');
    }

    #[Test]
    public function persistingWritesTheTypeWithTheKey(): void
    {
        $session        = $this->session();
        $photo          = new PhotoFixture('Dawn');
        $photo->remarks = [new RemarkFixture('golden')];
        $session->persist($photo);

        $video            = $session->getRepository(VideoFixture::class)->find(1);
        $moved            = $session->getRepository(RemarkFixture::class)->find(1); // a photo's remark
        self::assertInstanceOf(RemarkFixture::class, $moved);
        $moved->remarkable = $video;
        $session->flush();

        self::assertSame(
            [['video', 1, 'nice'], ['video', 1, 'loud'], ['photo', 1, 'warm'], ['photo', $photo->id, 'golden']],
            array_map(
                static fn(array $row): array => [$row['remarkable_type'], filter_var($row['remarkable_id'], FILTER_VALIDATE_INT), $row['body']],
                $this->connection->fetchAll('SELECT remarkable_type, remarkable_id, body FROM remarks ORDER BY id'),
            ),
        );
    }

    #[Test]
    public function anUnknownStoredTypeIsRefused(): void
    {
        $this->connection->execute("INSERT INTO remarks (remarkable_type, remarkable_id, body) VALUES ('podcast', 1, 'hm')");

        $this->expectException(UnknownMorphTypeException::class);
        $this->expectExceptionCode(5348);

        $this->session()->getRepository(RemarkFixture::class)->find(4);
    }

    private function session(): Session
    {
        $metadata    = new MetadataRegistry(new AttributeReader(), new MorphMap(['photo' => PhotoFixture::class, 'video' => VideoFixture::class]));
        $hydrator    = new ReadonlyHydrator(new TypeRegistry());
        $identityMap = new IdentityMap();
        $context     = new TenantContext();
        $unitOfWork  = new UnitOfWork($this->connection, $metadata, $identityMap, $hydrator, new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry());
        $loader      = (new RelationLoader($metadata, $hydrator, $identityMap, $this->connection))->withUnitOfWork($unitOfWork);
        $repos       = new RepositoryFactory(new TenantConnectionFactory($this->connection, $context), $metadata, $hydrator, $identityMap, $unitOfWork, $loader);

        return new Session($this->connection, $unitOfWork, $identityMap, $repos, $context, $loader);
    }
}
