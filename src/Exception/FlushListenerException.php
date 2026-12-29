<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── FlushListenerException ───────────────────────────────────────────

/**
 * One or more postFlush listeners failed after the flush committed: nothing
 * was rolled back.
 *
 * Family Runtime; code 5321.
 *
 * Preconditions: every listener has run; the exception counts the failures and
 * chains the first one as previous.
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
 * use KaririCode\ORM\Contract\FlushListener;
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
 * use KaririCode\ORM\Exception\FlushListenerException;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id = 1;
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $unitOfWork = new UnitOfWork(
 *     $db, new MetadataRegistry(new AttributeReader()), new IdentityMap(), $hydrator,
 *     new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry(),
 * );
 * $unitOfWork->addFlushListener(new class implements FlushListener {
 *     public function preFlush(array $pendingChanges): void {}
 *     public function postFlush(array $flushedChanges): void
 *     {
 *         throw new RuntimeException('The search index is away.');
 *     }
 * });
 * $unitOfWork->scheduleInsert(new Order());
 *
 * try {
 *     $unitOfWork->flush();
 * } catch (FlushListenerException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->failures === 1);
 * assert($db->fetchOne('SELECT COUNT(*) AS n FROM orders') === ['n' => 1]);   // already committed
 * ```
 *
 * References: Spec V4.3.3 §8.4; SPEC-001 §4.1.
 *
 * @since 4.7.0
 *
 * @api
 */
final class FlushListenerException extends RuntimeBase implements OrmException
{
    /** How many postFlush listeners failed. */
    public private(set) int $failures = 0;

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::PostFlushListenerFailed, message: $message, previous: $previous);
    }

    public static function postFlushFailed(int $failures, \Throwable $first): self
    {
        $failure = new self(message: "{$failures} postFlush listener(s) failed after COMMIT.", previous: $first);
        $failure->failures = $failures;

        return $failure;
    }
}
