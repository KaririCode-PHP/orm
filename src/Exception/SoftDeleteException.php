<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

// ── SoftDeleteException ──────────────────────────────────────────────

/**
 * A soft delete or restore the entity or its mapping does not allow. One
 * `catch` of it takes every class of its block.
 *
 * Codes 5251–5253, family Configuration: one final class per code
 * (EntityAlreadyDeletedException, EntityNotSoftDeletableException,
 * SoftDeleteColumnUnmappedException), each built by its named constructors
 * (ADR-022).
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
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Identity\IdentityMap;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\Outbox\OutboxWriter;
 * use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
 * use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
 * use KaririCode\ORM\Exception\EntityNotSoftDeletableException;
 * use KaririCode\ORM\Exception\SoftDeleteException;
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
 * } catch (SoftDeleteException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused instanceof EntityNotSoftDeletableException);
 * ```
 *
 * References: ADR-019, ADR-022; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @api
 */
interface SoftDeleteException extends OrmException {}
