<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Regression;

use KaririCode\ORM\Bulk\BulkOperator;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\QueryDefinitionException;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Hydration\TypeRegistry;
use KaririCode\ORM\Mapping\AttributeReader;
use KaririCode\ORM\Mapping\MetadataRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * chunkSize < 1 levava array_chunk() a lancar ValueError. A guarda vale
 * antes de qualquer outra checagem, inclusive com a lista vazia.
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
