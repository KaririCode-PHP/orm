<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── Repository ───────────────────────────────────────────────────────

/**
 * Persistence surface for one entity class: reads by id or Specification,
 * cursor pagination, and staging of saves and removals for the next flush.
 *
 * save() schedules an INSERT for an unknown identity and an UPDATE
 * otherwise; neither writes until Session::flush(). Reads return managed
 * instances from the IdentityMap when already loaded.
 *
 * Preconditions: ids are the entity's identity (an array keyed by column or
 * property name when composite).
 *
 * Thread-safety: repositories share the session's unit of work and
 * IdentityMap: request-scoped.
 *
 * Side effects: reads query the database; save() and remove() only stage.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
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
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public string $status = 'open';
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT)');
 * $db->execute("INSERT INTO orders VALUES (7, 'open')");
 * $metadata = new MetadataRegistry(new AttributeReader());
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $map = new IdentityMap();
 * $comparer = new SnapshotComparer($hydrator);
 * $uow = new UnitOfWork(
 *     $db, $metadata, $map, $hydrator, $comparer, new OutboxWriter(), new BehaviorRegistry(),
 * );
 * $loader = (new RelationLoader($metadata, $hydrator, $map, $db))->withUnitOfWork($uow);
 * $tenants = new TenantConnectionFactory($db, $context = new TenantContext());
 * $repositories = new RepositoryFactory($tenants, $metadata, $hydrator, $map, $uow, $loader);
 *
 * $orders = $repositories->for(Order::class);
 * $order = $orders->get(7);
 * $order->status = 'shipped';
 * $uow->flush();
 *
 * assert($db->fetchOne('SELECT status FROM orders') === ['status' => 'shipped']);
 * ```
 *
 * References: ADR-003; SPEC-001 §5.1.
 *
 * @template T of Entity
 *
 * @api
 */
interface Repository
{
    /**
     * Finds a single entity by its primary key.
     *
     * Returns null instead of throwing — callers decide how to handle absence.
     * Use get() when absence is an exceptional condition.
     *
     * @return T|null
     */
    public function find(mixed $id): ?Entity;

    /**
     * The entity, or EntityNotFoundException (Contract\Exception\NotFound) when none:
     * absence is a breach the caller asserted against (Spec V4.3.3 §9.3, E-036).
     *
     * @return T
     * @throws \KaririCode\ORM\Exception\EntityNotFoundException
     */
    public function get(mixed $id): Entity;

    /**
     * Returns all entities matching the given specification.
     *
     * @return list<T>
     */
    public function findAll(?Specification $specification = null): array;

    /**
     * Returns one entity matching the specification, or null.
     *
     * @return T|null
     */
    public function findOne(Specification $specification): ?Entity;

    /**
     * Cursor-based paginated result — avoids OFFSET performance degradation.
     *
     * @return \KaririCode\ORM\Core\Pagination\CursorPage<T>
     *
     * @throws \KaririCode\ORM\Exception\InvalidChunkSizeException when the limit is below 1 (5331)
     * @throws \KaririCode\ORM\Exception\CompositeKeyNotSupportedException when the entity has a composite key (5228)
     * @throws \KaririCode\ORM\Exception\InvalidCursorException when the cursor is malformed or holds
     *         anything but a plain value of the id (5230)
     * @throws \KaririCode\ORM\Exception\OrmException when the read fails, for example without an active
     *         tenant (5271) or when the database refuses the statement (5221)
     */
    public function paginate(
        ?Specification $specification,
        int $limit,
        ?string $cursor = null,
    ): \KaririCode\ORM\Core\Pagination\CursorPage;

    /**
     * Schedules the entity for INSERT or UPDATE on next flush().
     *
     * @param T $entity
     */
    public function save(Entity $entity): void;

    /**
     * Schedules the entity for DELETE on next flush().
     *
     * @param T $entity
     */
    public function remove(Entity $entity): void;

    /**
     * How many entities match the specification (all of them without one).
     */
    public function count(?Specification $specification = null): int;
}
