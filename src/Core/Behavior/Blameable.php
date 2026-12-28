<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Behavior;

// ── Blameable ────────────────────────────────────────────────────────

/**
 * Opts an entity into BlameableBehavior: names the properties that receive
 * the current user id on INSERT (both) and UPDATE (the updated one).
 *
 * Preconditions: the names are PHP property names, of mutable ?string
 * properties; a name the class lacks is skipped silently.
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
 * use KaririCode\ORM\Core\Behavior\Blameable;
 * use KaririCode\ORM\Core\Behavior\BlameableBehavior;
 * use KaririCode\ORM\Core\Behavior\UserContext;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'invoices'), Blameable(createdByProperty: 'author')]
 * final class Invoice implements EntityContract
 * {
 *     #[Id] public int $id = 1;
 *     public ?string $author = null;
 *     public ?string $updatedBy = null;
 * }
 *
 * $user = new class implements UserContext {
 *     public function currentUserId(): string
 *     {
 *         return 'u-42';
 *     }
 * };
 * $invoice = new Invoice();
 * $meta = (new AttributeReader())->read(Invoice::class);
 * (new BlameableBehavior($user))->onPrePersist($invoice, $meta);
 *
 * assert($invoice->author === 'u-42' && $invoice->updatedBy === 'u-42');
 * ```
 *
 * References: SPEC-001 §3.3.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Blameable
{
    public function __construct(
        public readonly string $createdByProperty = 'createdBy',
        public readonly string $updatedByProperty = 'updatedBy',
    ) {}
}
