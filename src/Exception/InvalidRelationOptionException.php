<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── InvalidRelationOptionException ───────────────────────────────────

/**
 * A #[Relation] with a fetch or cascade option the ORM does not know.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5346 (OrmCode::InvalidRelationOption).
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
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Exception\InvalidRelationOptionException;
 *
 * final class Author implements EntityContract {}
 *
 * #[Entity(table: 'posts')]
 * final class Post implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Relation(type: Relation::BELONGS_TO, targetEntity: Author::class, fetch: 'sometimes')]
 *     public ?Author $author = null;
 * }
 *
 * try {
 *     (new AttributeReader())->read(Post::class);
 * } catch (InvalidRelationOptionException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->property === 'author');
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class InvalidRelationOptionException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The mapped property the failure concerns. */
    public private(set) string $property = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::InvalidRelationOption, message: $message, previous: $previous);
    }

    /** The rejected option is not repeated in the message (E-047). */
    public static function on(string $class, string $property): self
    {
        $failure = new self("{$class}::\${$property}: #[Relation] fetch must be 'eager' or 'lazy', cascade only 'persist' and 'remove', and a polymorphic relation needs morphType.");
        $failure->class = $class;
        $failure->property = $property;

        return $failure;
    }
}
