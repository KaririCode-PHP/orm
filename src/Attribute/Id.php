<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Id ───────────────────────────────────────────────────────────────

/**
 * Marks the property that holds the entity's single-column primary key.
 *
 * 'assigned' (the default) inserts the value the application set, the
 * usual choice for UUIDs created in the constructor. 'identity' leaves the
 * column out of the INSERT and reads the generated value back with
 * lastInsertId(sequenceName) — PostgreSQL needs the sequence name of a
 * SERIAL column. 'sequence' is accepted but behaves like 'assigned': the ORM
 * never calls nextval().
 *
 * Preconditions: exactly one property carries it (MappingException
 * otherwise), or two or more carry #[CompositeId] instead. A #[Column] on
 * the same property names the column and its type; otherwise snake_case
 * and the inferred type apply. The id is never updated.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `#[Id(strategy: 'identity', sequenceName: 'orders_id_seq')] public readonly int $id;`
 *
 * References: ADR-001; SPEC-001 §3.1, §4.1.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Id
{
    public function __construct(
        public readonly string $strategy = 'assigned',
        public readonly ?string $sequenceName = null,
    ) {}
}
