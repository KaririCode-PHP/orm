<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── EntityNotSoftDeletableException ──────────────────────────────────

/**
 * A soft delete or restore of an entity without #[SoftDeletable].
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements SoftDeleteException, one
 * `catch` for its block.
 * Family Configuration; code 5253 (OrmCode::EntityNotSoftDeletable).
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
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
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
 * use KaririCode\ORM\Exception\EntityNotSoftDeletableException;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $unitOfWork = new UnitOfWork(
 *     $db, new MetadataRegistry(new AttributeReader()), new IdentityMap(), $hydrator,
 *     new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry(),
 * );
 *
 * try {
 *     $unitOfWork->scheduleRestore(new Order());
 * } catch (EntityNotSoftDeletableException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->entityClass === Order::class);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class EntityNotSoftDeletableException extends ConfigurationBase implements SoftDeleteException
{
    /** The entity class the failure concerns. */
    public private(set) string $entityClass = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::EntityNotSoftDeletable, message: $message, previous: $previous);
    }

    public static function on(string $entityClass): self
    {
        $failure = new self("{$entityClass} is not #[SoftDeletable].");
        $failure->entityClass = $entityClass;

        return $failure;
    }
}
