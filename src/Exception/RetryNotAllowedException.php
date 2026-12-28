<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── RetryNotAllowedException ─────────────────────────────────────────

/**
 * retryTransaction() refused: the session was not clean, or the attempts were out of range.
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
 * use KaririCode\ORM\Exception\RetryNotAllowedException;
 * use KaririCode\ORM\Session;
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
 * $session = new Session($db, $uow, $map, $repositories, new TenantContext(),
 *     new RelationLoader($metadata, $hydrator, $map, $db));
 * $db->beginTransaction();
 *
 * try {
 *     $session->retryTransaction(fn () => null);   // only the outermost work can be replayed
 * } catch (RetryNotAllowedException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::RetryNotAllowed->value);
 * ```
 *
 * References: ADR-022, ADR-024.
 *
 * @api
 */
final class RetryNotAllowedException extends RuntimeBase implements TransactionException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::RetryNotAllowed, message: $message, previous: $previous);
    }

    public static function insideWork(): self
    {
        return new self('retryTransaction() runs only outside a transaction and with no pending changes.');
    }

    public static function attemptsOutOfRange(): self
    {
        return new self('retryTransaction() takes from 1 to 10 attempts.');
    }
}
