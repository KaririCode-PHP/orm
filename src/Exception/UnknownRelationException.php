<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── UnknownRelationException ─────────────────────────────────────────

/**
 * A relation name the entity does not declare.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5207 (OrmCode::UnknownRelation).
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
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Identity\IdentityMap;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\Relation\RelationLoader;
 * use KaririCode\ORM\Exception\UnknownRelationException;
 *
 * #[Entity(table: 'posts')]
 * final class Post implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $loader = new RelationLoader(
 *     new MetadataRegistry(new AttributeReader()),
 *     new ReadonlyHydrator(new TypeRegistry()),
 *     new IdentityMap(),
 *     new Connection(new ConnectionConfig('sqlite::memory:', '', '')),
 * );
 *
 * try {
 *     $loader->loadEager([new Post()], 'comments');
 * } catch (UnknownRelationException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->name === 'comments');
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnknownRelationException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The relation name the entity does not declare. */
    public private(set) string $name = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnknownRelation, message: $message, previous: $previous);
    }

    public static function named(string $class, string $name): self
    {
        $failure = new self("{$class} has no relation named '{$name}'.");
        $failure->class = $class;
        $failure->name = $name;

        return $failure;
    }
}
