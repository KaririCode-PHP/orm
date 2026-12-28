<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Version ──────────────────────────────────────────────────────────

/**
 * Optimistic locking: the marked integer property is the row's version.
 *
 * INSERT writes 0. Each UPDATE adds `version = version + 1` to its SET and
 * `version = :expected` to its WHERE; no affected row means another
 * transaction changed the row first, and OptimisticLockException is thrown
 * with the class, id and expected version. After the UPDATE the property is
 * incremented in memory. The property is hydrated even without a #[Column]
 * of its own.
 *
 * Preconditions: the property is a mutable int (PHP forbids a default on a
 * readonly property, and the ORM writes it after each UPDATE).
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
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'accounts')]
 * final class Account implements EntityContract
 * {
 *     #[Id] public int $id;
 *
 *     #[Version]
 *     public int $version = 0;
 * }
 *
 * $meta = (new AttributeReader())->read(Account::class);
 *
 * assert($meta->hasOptimisticLock() && $meta->versionColumn === 'version');
 * ```
 *
 * References: ADR-011; SPEC-001 §4.3.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Version
{
    public function __construct(
        public readonly string $column = 'version',
    ) {}
}
