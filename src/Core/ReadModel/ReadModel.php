<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\ReadModel;

// ── ReadModel ────────────────────────────────────────────────────────

/**
 * Marker for a CQRS read model: a DTO built from a query row, never
 * tracked by the unit of work nor kept in the IdentityMap.
 *
 * ReadModelHydrator builds it through its constructor, matching each
 * parameter to a column by its snake_case name or its own name.
 *
 * Preconditions: a constructor whose parameters name the selected columns;
 * readonly promoted properties are the usual shape.
 *
 * Thread-safety: immutable when readonly.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\ReadModel\ReadModel;
 * use KaririCode\ORM\Core\ReadModel\ReadModelHydrator;
 *
 * final readonly class OrderSummary implements ReadModel
 * {
 *     public function __construct(public string $id, public int $itemCount) {}
 * }
 *
 * $row = ['id' => 'A-17', 'item_count' => '3'];
 * $summary = (new ReadModelHydrator())->hydrate(OrderSummary::class, $row);
 *
 * assert($summary instanceof OrderSummary && $summary->itemCount === 3);
 * ```
 *
 * References: ADR-012; SPEC-001 §2.
 *
 * @api
 */
interface ReadModel {}
