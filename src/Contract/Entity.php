<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── Entity ───────────────────────────────────────────────────────────

/**
 * Marker for the classes the ORM persists; the mapping itself comes from
 * attributes (#[Entity], #[Id], #[Column] …) read into ClassMetadata.
 *
 * The unit of work tracks the instance it hydrated or was given, so state
 * changes are made on that instance; an immutable with*() copy would not
 * be tracked. readonly suits the identity and columns set once; the
 * version, soft-delete stamp, timestamps and blame properties must stay
 * mutable because the ORM writes them after hydration.
 *
 * Preconditions: a class carrying #[Entity] implements it (MappingException
 * otherwise).
 *
 * Thread-safety: entities are request-scoped objects.
 *
 * Side effects: none.
 *
 * Example: `#[Entity(table: 'orders')] final class Order implements Entity { ... }`
 *
 * References: ADR-001, ADR-005; SPEC-001 §3.
 *
 * @api
 */
interface Entity {}
