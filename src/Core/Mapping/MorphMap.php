<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Mapping;

use KaririCode\ORM\Exception\UnknownMorphTypeException;
use KaririCode\ORM\Contract\Entity;

// ── MorphMap ─────────────────────────────────────────────────────────

/**
 * The names polymorphic relations store for entity classes: an alias per
 * class ('post' => Post::class), so a morph type column holds a short,
 * stable name instead of a class name that moves with refactorings.
 *
 * aliasOf() gives the alias written for a class (the class name itself when
 * it has none); classOf() the class a stored type names, an alias or a
 * class name. MetadataRegistry carries the map, so the relation loader and
 * the unit of work read the same one.
 *
 * Preconditions: aliases are unique; a stored type that is neither an alias
 * nor an entity class is refused (UnknownMorphTypeException).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\MorphMap;
 *
 * final class Post implements EntityContract {}
 *
 * $map = new MorphMap(['post' => Post::class]);
 *
 * assert($map->aliasOf(Post::class) === 'post');   // what the type column stores
 * assert($map->classOf('post') === Post::class);
 * ```
 *
 * References: ADR-018; SPEC-001 §8.3; Laravel, Eloquent Relationships
 * (custom polymorphic types).
 *
 * @api
 */
final class MorphMap
{
    /** @param array<string, class-string<Entity>> $classes alias => entity class */
    public function __construct(private readonly array $classes = []) {}

    /** The type stored for $class: its alias, or its name when it has none. */
    public function aliasOf(string $class): string
    {
        $alias = array_search(needle: $class, haystack: $this->classes, strict: true);

        return is_string($alias) ? $alias : $class;
    }

    /**
     * The entity class a stored type names.
     *
     * @return class-string<Entity>
     */
    public function classOf(string $type): string
    {
        $class = $this->classes[$type] ?? $type;

        return is_a(object_or_class: $class, class: Entity::class, allow_string: true) ? $class : throw UnknownMorphTypeException::inRelation();
    }
}
