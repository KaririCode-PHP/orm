<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Auditable ────────────────────────────────────────────────────────

/**
 * Change-log opt-in: every UPDATE of the entity also writes one row to an
 * audit table, in the same flush transaction.
 *
 * The row holds entity_class, entity_id (a composite identity as JSON),
 * changes (JSON of column => [before, after]) and created_at, a PHP
 * timestamp bound like the soft-delete stamp. actor_id is written only when
 * withActor is true, from the BehaviorRegistry's current actor (null when
 * none is set). INSERT and DELETE are not audited. The row is not written
 * through the outbox: it rolls back with the UPDATE.
 *
 * Preconditions: the audit table exists with those columns (actor_id only
 * with withActor). AuditableBehavior::createTableDdl() gives PostgreSQL DDL
 * for it, and MigrationGenerator emits that DDL for the entities a caller
 * passes as auditable.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none; UnitOfWork reads it from ClassMetadata.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Auditable;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'users'), Auditable(table: 'users_audit', withActor: false)]
 * final class User implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $audit = (new AttributeReader())->read(User::class)->auditable;
 *
 * assert($audit?->table === 'users_audit' && $audit->withActor === false);
 * ```
 *
 * References: SPEC-001 §3.3; ADR-014.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Auditable
{
    public function __construct(
        /** Target audit table name. */
        public readonly string $table     = '_orm_audit_log',
        /**
         * When true, AuditableBehavior reads the actor_id from
         * BehaviorContext::actorId (set by Blameable infrastructure).
         */
        public readonly bool   $withActor = true,
    ) {}
}
