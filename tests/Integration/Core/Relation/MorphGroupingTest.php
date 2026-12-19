<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Mapping\MorphMap;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Exception\TenantBoundaryException;
use KaririCode\ORM\Exception\UnknownMorphTypeException;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\ScopedReference;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\TenantNoteFixture;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MorphGroupingTest extends TestCase
{
    private RelationLoader $loader;
    private InMemoryQueryLogger $log;
    private Connection $db;

    protected function setUp(): void
    {
        // Model a driver budget deterministically across SQLite builds.
        $pdo = new class ('sqlite::memory:') extends \PDO {
            /** @param array<array-key, mixed> $options */
            #[\Override]
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (substr_count($query, ':') > 999) {
                    throw new \PDOException('Too many bind variables');
                }
                return parent::prepare($query, $options);
            }
        };
        $this->log = new InMemoryQueryLogger();
        $this->db = new Connection(static fn(): \PDO => $pdo, queryLogger: $this->log);
        $this->db->execute('CREATE TABLE tenant_notes (id TEXT PRIMARY KEY, tenant_id TEXT, body TEXT)');
        $this->db->execute("INSERT INTO tenant_notes VALUES ('1','acme','own'), ('2','other','hidden'), ('01','acme','distinct')");
        $context = new TenantContext();
        $context->set('acme');
        $map = new IdentityMap();
        $map->bindContext($context);
        $metadata = new MetadataRegistry(new AttributeReader(), new MorphMap(['note' => TenantNoteFixture::class]));
        $this->loader = new RelationLoader($metadata, new ReadonlyHydrator(new TypeRegistry()), $map, $this->db);
        $this->log->reset();
    }

    #[Test]
    public function deduplicationPreservesDistinctKeysAndTenantScope(): void
    {
        $parents = [
            new ScopedReference(1, 'note', 1), new ScopedReference(2, 'note', '1'),
            new ScopedReference(3, 'note', '01'), new ScopedReference(4, 'note', 2),
            new ScopedReference(5, null, 1), new ScopedReference(6, 'note', null),
        ];
        $this->loader->loadEager($parents, 'target');
        self::assertInstanceOf(TenantNoteFixture::class, $parents[0]->target);
        self::assertSame($parents[0]->target, $parents[1]->target);
        self::assertInstanceOf(TenantNoteFixture::class, $parents[2]->target);
        self::assertSame('distinct', $parents[2]->target->body);
        self::assertNull($parents[3]->target);
        self::assertNull($parents[4]->target);
        self::assertNull($parents[5]->target);
        self::assertCount(1, $this->log->all());
        self::assertSame(['k_0' => '1', 'k_1' => '01', 'k_2' => 2, '__tenant_id' => 'acme'], $this->log->all()[0]['bindings']);
    }

    #[Test]
    public function missingKeysSkipSqlAndUnknownTypesAreRejected(): void
    {
        $this->loader->loadEager([new ScopedReference(1, null, 1), new ScopedReference(2, 'note', null)], 'target');
        self::assertSame([], $this->log->all());
        $this->expectException(UnknownMorphTypeException::class);
        $this->loader->loadEager([new ScopedReference(3, 'unknown', 1)], 'target');
    }

    #[Test]
    public function mixedTenantsAreRefusedBeforeGrouping(): void
    {
        $this->expectException(TenantBoundaryException::class);
        try {
            $this->loader->loadEager([new ScopedReference(1, 'note', 1), new ScopedReference(2, 'note', 2, 'other')], 'target');
        } finally {
            self::assertSame([], $this->log->all());
        }
    }

    #[Test]
    public function repeatedKeysFitTheBindBudgetAndOverflowRollsBack(): void
    {
        $parents = [];
        for ($i = 1; $i <= 998; ++$i) {
            $parents[] = new ScopedReference($i, 'note', $i);
        }
        $parents[] = new ScopedReference(999, 'note', '1');
        $this->loader->loadEager($parents, 'target');
        self::assertCount(1, $this->log->all());
        self::assertCount(999, $this->log->all()[0]['bindings']);
        self::assertSame($parents[0]->target, $parents[998]->target);

        $parents[] = new ScopedReference(1000, 'note', 999);
        $this->expectException(QueryException::class);
        try {
            $this->loader->loadEager($parents, 'target');
        } finally {
            self::assertFalse($this->db->inTransaction());
        }
    }
}
