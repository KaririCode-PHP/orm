<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Auditable ────────────────────────────────────────────────────────

/**
 * Marks an entity for full change-log persistence.
 *
 * On every flush that produces an UPDATE, AuditableBehavior writes one row to
 * the audit table carrying: entity_class, entity_id, actor_id, changes (JSONB),
 * created_at. The write happens inside the flush transaction — atomically with
 * the UPDATE itself.
 *
 * MigrationGenerator emits the audit table DDL when it detects this attribute.
 *
 * Usage:
 *
 *   #[Entity(table: 'users'), Auditable]
 *   final class User { ... }
 *
 *   // Custom table + with actor tracking:
 *   #[Auditable(table: 'users_audit', withActor: true)]
 *
 * ADR-ORM-017 §2: Audit writes are synchronous within the flush TX.
 * They are NOT written via the outbox — if the TX rolls back, the audit row
 * is also rolled back, preserving consistency.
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
