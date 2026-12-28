<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── CompositeKeyNotSupportedException ────────────────────────────────

/**
 * An operation that does not take composite-key entities.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements QueryDefinitionException, one
 * `catch` for its block.
 * Family Validation; code 5228 (OrmCode::CompositeKeyNotSupported).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\CompositeId;
 * use KaririCode\ORM\Attribute\Entity;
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
 * use KaririCode\ORM\Exception\CompositeKeyNotSupportedException;
 *
 * #[Entity(table: 'order_lines')]
 * final class OrderLine implements EntityContract
 * {
 *     #[CompositeId] public string $orderId;
 *     #[CompositeId] public string $sku;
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
 *
 * try {
 *     $repositories->for(OrderLine::class)->paginate(null, 20);
 * } catch (CompositeKeyNotSupportedException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->operation === 'paginate');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class CompositeKeyNotSupportedException extends ValidationBase implements QueryDefinitionException
{
    /** The operation that does not take composite keys. */
    public private(set) string $operation = '';

    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::CompositeKeyNotSupported, message: $message, previous: $previous);
    }

    public static function inOperation(string $operation, string $class): self
    {
        $failure = new self("{$operation}() does not support composite-key entities ({$class}).");
        $failure->operation = $operation;
        $failure->class = $class;

        return $failure;
    }
}
