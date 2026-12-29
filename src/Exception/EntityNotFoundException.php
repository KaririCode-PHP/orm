<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

// ── EntityNotFoundException ──────────────────────────────────────────

/**
 * A lookup that found no entity. One `catch` of it takes every class of its
 * block.
 *
 * Codes 5241–5242, family NotFound: one final class per code
 * (EntityNotFoundByIdException, EntityNotFoundBySpecificationException),
 * each built by its named constructors (ADR-022).
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace; messages never repeat request data (E-047).
 *
 * Thread-safety: an interface; no state.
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
 * use KaririCode\ORM\Exception\EntityNotFoundException;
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
 * } catch (EntityNotFoundException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused instanceof EntityNotFoundByIdException);
 * ```
 *
 * References: ADR-019, ADR-022; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @api
 */
interface EntityNotFoundException extends OrmException {}
