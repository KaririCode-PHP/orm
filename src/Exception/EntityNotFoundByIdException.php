<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\NotFoundException as NotFoundBase;

// ── EntityNotFoundByIdException ──────────────────────────────────────

/**
 * No entity of the class has the identifier asked for.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements EntityNotFoundException, one
 * `catch` for its block.
 * Family NotFound; code 5241 (OrmCode::EntityNotFoundById).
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
 * use KaririCode\ORM\Exception\EntityNotFoundByIdException;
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
 * $db->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
 *
 * try {
 *     $repositories->for(Order::class)->get(42);
 * } catch (EntityNotFoundByIdException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->id === 42);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class EntityNotFoundByIdException extends NotFoundBase implements EntityNotFoundException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The identifier of the entity. */
    public private(set) mixed $id = null;

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::EntityNotFoundById, message: $message, previous: $previous);
    }

    /** The identifier is not echoed (E-047). */
    public static function forId(string $class, mixed $id): self
    {
        $failure = new self("No {$class} entity exists with the requested identifier.");
        $failure->class = $class;
        $failure->id = $id;

        return $failure;
    }
}
