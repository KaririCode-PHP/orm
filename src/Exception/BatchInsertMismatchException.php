<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── BatchInsertMismatchException ─────────────────────────────────────

/**
 * The Unit of Work grouped INSERT affected fewer rows than it carried.
 *
 * Preconditions: thrown before the operation changes anything it refuses.
 * Thread-safety: immutable once built.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Attribute\MapPromoted;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Identity\IdentityMap;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\Outbox\OutboxWriter;
 * use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
 * use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
 * use KaririCode\ORM\Exception\BatchInsertMismatchException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * #[Entity(table: 'tags'), MapPromoted(throughConstructor: true)]
 * final readonly class Tag implements EntityContract
 * {
 *     public function __construct(#[Id] public int $id, public string $name) {}
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT)');
 * // A trigger that silently drops a row, as a partitioning rule or a filter could
 * $db->execute("CREATE TRIGGER skip BEFORE INSERT ON tags WHEN new.name = 'spam'
 *     BEGIN SELECT RAISE(IGNORE); END");
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $unitOfWork = new UnitOfWork(
 *     $db, new MetadataRegistry(new AttributeReader()), new IdentityMap(), $hydrator,
 *     new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry(),
 * );
 * $unitOfWork->scheduleInsert(new Tag(1, 'news'));
 * $unitOfWork->scheduleInsert(new Tag(2, 'spam'));
 *
 * try {
 *     $unitOfWork->flush();
 * } catch (BatchInsertMismatchException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::BatchInsertMismatch->value);
 * ```
 *
 * References: ADR-022, ADR-024.
 *
 * @api
 */
final class BatchInsertMismatchException extends RuntimeBase implements OrmException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::BatchInsertMismatch, message: $message, previous: $previous);
    }

    public static function rowsMissing(): self
    {
        return new self('The grouped INSERT of the flush wrote fewer rows than it sent; the transaction rolls back.');
    }
}
