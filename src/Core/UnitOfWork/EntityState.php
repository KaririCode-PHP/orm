<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\UnitOfWork;

// ── EntityState ──────────────────────────────────────────────────────

/**
 * The lifecycle states of an entity in a unit of work, as
 * UnitOfWork::stateOf() and Session::stateOf() report them.
 *
 * New: scheduled for INSERT by persist(), not flushed yet. Managed: loaded,
 * or flushed, and compared with its snapshot at the next flush (a restore
 * pending included). Removed: scheduled for deletion by remove() or
 * forceDelete(), not flushed yet. Detached: unknown to the unit of work,
 * because it was never persisted, its deletion was flushed, it was
 * streamed, or the unit of work was reset (Session::resetForRequest()).
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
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
 * use KaririCode\ORM\Core\UnitOfWork\EntityState;
 * use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
 * use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id = 1;
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $unitOfWork = new UnitOfWork(
 *     $db, new MetadataRegistry(new AttributeReader()), new IdentityMap(), $hydrator,
 *     new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry(),
 * );
 * $order = new Order();
 *
 * assert($unitOfWork->stateOf($order) === EntityState::Detached);
 * $unitOfWork->scheduleInsert($order);
 * assert($unitOfWork->stateOf($order) === EntityState::New);
 * ```
 *
 * References: ADR-014, ADR-018; SPEC-001 §4; Doctrine ORM 3.7, Working
 * with Objects (entity states).
 *
 * @api
 */
enum EntityState
{
    case New;
    case Managed;
    case Removed;
    case Detached;
}
