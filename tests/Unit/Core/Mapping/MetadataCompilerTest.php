<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping;

use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataCompiler;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Exception\MissingCompiledMappingException;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\PromotedFixture;
use KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture\ReviewFixture;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MetadataCompilerTest extends TestCase
{
    #[Test]
    public function promotedRowsShareAnInsertAndKeepTheirManagedIdentities(): void
    {
        $log = new \KaririCode\ORM\Core\Logging\InMemoryQueryLogger();
        $db = \KaririCode\ORM\Tests\Support\Databases::sqlite($log);
        $db->execute('CREATE TABLE reports (id INTEGER PRIMARY KEY, display_name TEXT, details TEXT, recorded_at TEXT, reference TEXT)');
        $session = \KaririCode\ORM\Tests\Support\SessionFactory::create($db);
        $first = new PromotedFixture(1, 'A', [], null, '550e8400-e29b-41d4-a716-446655440000');
        $session->persist($first);
        $session->persist(new PromotedFixture(2, 'B', [], null, '550e8400-e29b-41d4-a716-446655440001'));
        $session->flush();
        self::assertCount(1, $log->containing('INSERT INTO reports'));
        self::assertSame($first, $session->getRepository(PromotedFixture::class)->find(1));
        self::assertSame(2, $session->getRepository(PromotedFixture::class)->count());
    }

    #[Test]
    public function compiledMappingsHydratePromotedValuesAndRejectMissingClasses(): void
    {
        $registry = new MetadataRegistry(new AttributeReader());
        $registry->warmUp([PromotedFixture::class]);
        $file = tempnam(sys_get_temp_dir(), 'mapping');
        self::assertIsString($file);
        try {
            file_put_contents($file, (new MetadataCompiler())->compile($registry));
            $entries = require $file;
            self::assertIsArray($entries);
            self::assertSameSize($registry->all(), $entries);
            self::assertContainsOnlyInstancesOf(\KaririCode\ORM\Core\Mapping\ClassMetadata::class, $entries);
            $runtime = MetadataRegistry::compiled($entries);
        } finally {
            unlink($file);
        }
        self::assertEquals($registry->all(), $runtime->all());
        $meta = $runtime->get(PromotedFixture::class);
        $hydrator = new ReadonlyHydrator(new TypeRegistry());
        $entity = $hydrator->hydrate($meta, [
            'id' => 1, 'display_name' => 'Test', 'details' => '{"total":2}',
            'recorded_at' => '2026-01-01 05:00:00-03:00', 'reference' => '550e8400-e29b-41d4-a716-446655440000',
        ]);
        self::assertInstanceOf(PromotedFixture::class, $entity);
        self::assertSame(['total' => 2], $entity->details);
        self::assertSame('08:00 UTC', $entity->recordedAt?->format('H:i T'));
        self::assertSame('Test', $entity->displayName);
        self::assertTrue($meta->throughConstructor);
        self::assertSame('Test', $hydrator->extract($meta, $entity)['display_name']);
        $this->expectException(MissingCompiledMappingException::class);
        $runtime->get(ReviewFixture::class);
    }
}
