<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

/**
 * Enables convention mapping of public promoted readonly values on one entity.
 *
 * Preconditions: keep #[Id] explicit. #[Column] overrides the convention.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Attribute\MapPromoted;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'users'), MapPromoted]
 * final class User implements EntityContract
 * {
 *     public function __construct(
 *         #[Id] public readonly int $id,
 *         public readonly string $displayName,
 *     ) {}
 * }
 *
 * $column = (new AttributeReader())->read(User::class)->columnForProperty('displayName');
 *
 * assert($column?->columnName === 'display_name');
 * ```
 *
 * References: SPEC-001 §3.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class MapPromoted
{
    /** The opt-in constructor must be pure and reconstitute every column. */
    public function __construct(public bool $throughConstructor = false) {}
}
