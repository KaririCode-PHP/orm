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
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public string $id;
 * }
 *
 * assert((new AttributeReader())->read(Order::class)->table === 'orders');
 * ```
 *
 * References: ADR-001, ADR-005; SPEC-001 §3.
 *
 * @api
 */
interface Entity {}
