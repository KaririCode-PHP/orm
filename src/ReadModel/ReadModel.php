<?php

declare(strict_types=1);

namespace KaririCode\ORM\ReadModel;

// ── ReadModel ────────────────────────────────────────────────────────

/**
 * Marks a DTO class as a CQRS read-model projection.
 *
 * Read models differ from entities in three critical ways:
 *  1. They are never tracked by UnitOfWork — no change-detection overhead.
 *  2. They are never stored in IdentityMap — always fresh from the DB.
 *  3. They are hydrated via ReadModelHydrator (constructor injection),
 *     not via Reflection setValue on readonly properties.
 *
 * Typical usage:
 *
 *   final readonly class OrderSummaryView implements ReadModel
 *   {
 *       public function __construct(
 *           public string $id,
 *           public string $status,
 *           public int    $itemCount,
 *           public float  $total,
 *       ) {}
 *   }
 */
interface ReadModel {}
