<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConflictException as ConflictBase;

// ── OptimisticLockException ──────────────────────────────────────────

/**
 * Another transaction changed the row after it was loaded: the UPDATE guarded
 * by #[Version] matched no row.
 *
 * Family Conflict, a subfamily of Runtime (ADR-021): an edge answers 409
 * (HTTP) or ABORTED (gRPC), and a queue retries with backoff. It extends
 * the Conflict base of kariricode/exception since 7.0.0 (ADR-022); a catch of
 * `Runtime` still catches it. Code 5235.
 *
 * Preconditions: the message names the class and the expected version, not the
 * id; the flush has rolled back, so reload the entity and retry.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Attribute\Version;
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
 * use KaririCode\ORM\Exception\OptimisticLockException;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id = 7;
 *     #[Column] public string $status = 'open';
 *     #[Version] public int $version = 0;
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT, version INTEGER)');
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $unitOfWork = new UnitOfWork(
 *     $db, new MetadataRegistry(new AttributeReader()), new IdentityMap(), $hydrator,
 *     new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry(),
 * );
 * $order = new Order();
 * $unitOfWork->scheduleInsert($order);
 * $unitOfWork->flush();
 * $db->execute('UPDATE orders SET version = 1 WHERE id = 7');   // another request got there first
 * $order->status = 'shipped';
 *
 * try {
 *     $unitOfWork->flush();
 * } catch (OptimisticLockException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->expectedVersion === 0);
 * ```
 *
 * References: ADR-011; ADR-021; Spec V4.3.3 §8.4; SPEC-001 §4.3;
 * KaririCode Specification ADR-001.
 *
 * @since 4.7.0
 *
 * @api
 */
final class OptimisticLockException extends ConflictBase implements OrmException
{
    /** The entity class the failure concerns. */
    public private(set) string $entityClass = '';

    /** The identifier of the entity. */
    public private(set) mixed $id = null;

    /** The version the flush expected to find. */
    public private(set) int $expectedVersion = 0;

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::VersionMismatch, message: $message, previous: $previous);
    }

    /** The identifier is not echoed (E-047); reload the entity and retry. */
    public static function versionMismatch(string $entityClass, mixed $id, int $expectedVersion): self
    {
        $failure = new self("{$entityClass} was modified concurrently (expected version {$expectedVersion}). Reload and retry.");
        $failure->entityClass = $entityClass;
        $failure->id = $id;
        $failure->expectedVersion = $expectedVersion;

        return $failure;
    }
}
