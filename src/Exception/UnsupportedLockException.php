<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

/**
 * Row locking requires PostgreSQL or MySQL with the requested lock mode.
 *
 * Preconditions: thrown before accepting an unsafe operation.
 * Thread-safety: immutable once built.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Identity\IdentityMap;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\Outbox\OutboxWriter;
 * use KaririCode\ORM\Core\Relation\RelationLoader;
 * use KaririCode\ORM\Core\Repository\RepositoryFactory;
 * use KaririCode\ORM\Core\Tenancy\TenantContext;
 * use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
 * use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
 * use KaririCode\ORM\Exception\OrmCode;
 * use KaririCode\ORM\Exception\UnsupportedLockException;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $metadata = new MetadataRegistry(new AttributeReader());
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $map = new IdentityMap();
 * $uow = new UnitOfWork(
 *     $db, $metadata, $map, $hydrator,
 *     new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry(),
 * );
 * $repositories = new RepositoryFactory(
 *     new TenantConnectionFactory($db, new TenantContext()), $metadata, $hydrator, $map, $uow,
 *     new RelationLoader($metadata, $hydrator, $map, $db),
 * );
 * $db->beginTransaction();
 *
 * try {
 *     $repositories->for(Order::class)->lock(7);   // SQLite has no row locks
 * } catch (UnsupportedLockException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::UnsupportedLock->value);
 * ```
 *
 * References: ADR-022.
 *
 * @api
 */
final class UnsupportedLockException extends RuntimeBase implements TransactionException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: OrmCode::UnsupportedLock, message: $message);
    }

    public static function onDriver(): self
    {
        return new self('Row locking requires PostgreSQL or MySQL with the requested lock mode.');
    }
}
