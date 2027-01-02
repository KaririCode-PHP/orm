<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── PropertyNotWritableException ─────────────────────────────────────

/**
 * A mapped property that cannot be written: by the hydrator, with the id that
 * the database generates, or with the foreign key that a relation gives.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements HydrationException, one
 * `catch` for its block.
 * Family Runtime; code 5211 (OrmCode::PropertyNotWritable). persist() raises
 * it for an entity whose readonly id is set already, such as one whose row
 * was deleted: its INSERT would give it an id that it cannot take. flush()
 * raises it when a relation names another row than a readonly foreign key.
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
 * use KaririCode\ORM\Attribute\Version;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Exception\PropertyNotWritableException;
 *
 * #[Entity(table: 'documents')]
 * final class Document implements EntityContract
 * {
 *     // One readonly property cannot take both the id and the version column
 *     #[Id, Version] public readonly int $id;
 * }
 *
 * $metadata = (new AttributeReader())->read(Document::class);
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 *
 * try {
 *     $hydrator->hydrate($metadata, ['id' => 1, 'version' => 2]);
 * } catch (PropertyNotWritableException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->property === 'id');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class PropertyNotWritableException extends RuntimeBase implements HydrationException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The mapped property the failure concerns. */
    public private(set) string $property = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::PropertyNotWritable, message: $message, previous: $previous);
    }

    public static function during(string $class, string $property): self
    {
        $failure = new self("Cannot write {$class}::\${$property} during hydration.");
        $failure->class = $class;
        $failure->property = $property;

        return $failure;
    }

    /** The property is readonly and set already, so the id of a new row cannot be written to it. */
    public static function withGeneratedId(string $class, string $property): self
    {
        $failure = new self("Cannot write the id that the database generates to {$class}::\${$property}: it is readonly and set already. Persist a new instance.");
        $failure->class = $class;
        $failure->property = $property;

        return $failure;
    }

    /** The property is readonly and names a row already, and a relation names another. */
    public static function withForeignKey(string $class, string $property): self
    {
        $failure = new self("Cannot write the foreign key that a relation gives to {$class}::\${$property}: it is readonly and set already. Relations that share it must name the row that it names; for another row, persist a new instance.");
        $failure->class = $class;
        $failure->property = $property;

        return $failure;
    }
}
