<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\Bulk\BulkOperator;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\QueryDefinitionException;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A chunkSize below 1 made array_chunk() throw ValueError. The guard runs
 * before any other check, even for an empty list.
 */
final class BulkChunkSizeTest extends TestCase
{
    /** @return iterable<string, array{\Closure(BulkOperator): mixed}> */
    public static function operations(): iterable
    {
        yield 'insert' => [static fn(BulkOperator $b): int => $b->insert([], 0)];
        yield 'update' => [static fn(BulkOperator $b): int => $b->update([], ['title'], 0)];
        yield 'delete' => [static fn(BulkOperator $b): int => $b->delete([], -1)];
        yield 'upsert' => [static fn(BulkOperator $b): int => $b->upsert([], ['id'], null, 0)];
    }

    #[DataProvider('operations')]
    public function testRejectsChunkSizeBelowOne(\Closure $operation): void
    {
        $bulk = new BulkOperator(
            $this->createMock(DatabaseConnection::class),
            new MetadataRegistry(new AttributeReader()),
            new ReadonlyHydrator(new TypeRegistry()),
        );

        $this->expectException(QueryDefinitionException::class);
        $this->expectExceptionCode(5331);
        $operation($bulk);
    }
}
