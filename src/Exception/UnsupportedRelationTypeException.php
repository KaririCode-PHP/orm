<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── UnsupportedRelationTypeException ─────────────────────────────────

/**
 * A #[Relation] type the ORM does not load.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5208 (OrmCode::UnsupportedRelationType).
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
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Identity\IdentityMap;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\Relation\RelationLoader;
 * use KaririCode\ORM\Exception\UnsupportedRelationTypeException;
 *
 * final class Tag implements EntityContract {}
 *
 * #[Entity(table: 'posts')]
 * final class Post implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Relation(type: 'has_tree', targetEntity: Tag::class)]
 *     public array $tags = [];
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
 *     $loader->loadEager([new Post()], 'tags');
 * } catch (UnsupportedRelationTypeException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->type === 'has_tree');
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnsupportedRelationTypeException extends ConfigurationBase implements MappingException
{
    /** The type the failure concerns. */
    public private(set) string $type = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnsupportedRelationType, message: $message, previous: $previous);
    }

    public static function named(string $type): self
    {
        $failure = new self("Relation type '{$type}' is not supported.");
        $failure->type = $type;

        return $failure;
    }
}
