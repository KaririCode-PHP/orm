<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── NewEntityNotPersistedException ───────────────────────────────────

/**
 * A relation that holds, at flush, an entity without a row that is neither
 * persisted nor cascaded: a new one, or one whose row an earlier flush deleted.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5347 (OrmCode::NewEntityNotPersisted).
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
 * use KaririCode\ORM\Attribute\Relation;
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
 * use KaririCode\ORM\Exception\NewEntityNotPersistedException;
 *
 * #[Entity(table: 'authors')]
 * final class Author implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 * #[Entity(table: 'posts')]
 * final class Post implements EntityContract
 * {
 *     #[Id] public int $id = 1;
 *     #[Relation(type: Relation::BELONGS_TO, targetEntity: Author::class)]   // no cascade
 *     public ?Author $author = null;
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $unitOfWork = new UnitOfWork(
 *     $db, new MetadataRegistry(new AttributeReader()), new IdentityMap(), $hydrator,
 *     new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry(),
 * );
 * $post = new Post();
 * $post->author = new Author();
 * $unitOfWork->scheduleInsert($post);
 *
 * try {
 *     $unitOfWork->flush();
 * } catch (NewEntityNotPersistedException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->property === 'author');
 * ```
 *
 * References: ADR-001, ADR-018, ADR-019, ADR-022; SPEC-001 §8.4, §13.
 *
 * @api
 */
final class NewEntityNotPersistedException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The mapped property the failure concerns. */
    public private(set) string $property = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::NewEntityNotPersisted, message: $message, previous: $previous);
    }

    public static function at(string $class, string $property): self
    {
        $failure = new self("{$class}::\${$property} holds an entity without a row that is neither persisted nor cascaded: persist it or add cascade: ['persist'].");
        $failure->class = $class;
        $failure->property = $property;

        return $failure;
    }
}
