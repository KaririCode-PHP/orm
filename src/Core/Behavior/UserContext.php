<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Behavior;

// ── UserContext ──────────────────────────────────────────────────────

/**
 * Port to the application's authentication: the id of the user acting now,
 * which BlameableBehavior stamps.
 *
 * Preconditions: return null when no user is authenticated (CLI, jobs);
 * BlameableBehavior then stamps nothing.
 *
 * Thread-safety: implementations read request-scoped state; in a
 * long-running worker they must resolve the current request's user.
 *
 * Side effects: none expected.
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
 * $session = ['user_id' => 'u-42'];   // what your authentication keeps for the request
 *
 * $user = new class($session) implements UserContext {
 *     public function __construct(private readonly array $session) {}
 *
 *     public function currentUserId(): ?string
 *     {
 *         return $this->session['user_id'] ?? null;
 *     }
 * };
 * $invoice = new Invoice();
 * $meta = (new AttributeReader())->read(Invoice::class);
 * (new BlameableBehavior($user))->onPrePersist($invoice, $meta);
 *
 * assert($invoice->author === 'u-42');
 * ```
 *
 * References: SPEC-001 §3.3.
 *
 * @api
 */
interface UserContext
{
    public function currentUserId(): ?string;
}
