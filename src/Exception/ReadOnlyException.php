<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── ReadOnlyException ────────────────────────────────────────────────

/**
 * persist(), save() of a known entity, remove() or forceDelete() was called on
 * an entity declared #[Entity(readOnly: true)].
 *
 * Family Runtime; code 5261.
 *
 * Preconditions: thrown when the change is staged, before any SQL.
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
 * use KaririCode\ORM\Exception\ReadOnlyException;
 *
 * #[Entity(table: 'countries', readOnly: true)]
 * final class Country implements EntityContract
 * {
 *     #[Id] public string $code = 'BR';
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
 *     $unitOfWork->scheduleInsert(new Country());
 * } catch (ReadOnlyException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->entityClass === Country::class);
 * ```
 *
 * References: Spec V4.3.3 §8.4, E-047; SPEC-001 §13.
 *
 * @since 4.7.0
 *
 * @api
 */
final class ReadOnlyException extends RuntimeBase implements OrmException
{
    /** The entity class the failure concerns. */
    public private(set) string $entityClass = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::ReadOnlyMutation, message: $message, previous: $previous);
    }

    public static function mutationNotAllowed(string $entityClass): self
    {
        $failure = new self("Cannot persist or remove {$entityClass}: the entity is declared readOnly.");
        $failure->entityClass = $entityClass;

        return $failure;
    }
}
