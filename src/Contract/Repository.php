<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── Repository ───────────────────────────────────────────────────────

/**
 * Persistence surface for one entity class: reads by id or Specification,
 * cursor pagination, and staging of saves and removals for the next flush.
 *
 * save() schedules an INSERT for an unknown identity and an UPDATE
 * otherwise; neither writes until Session::flush(). Reads return managed
 * instances from the IdentityMap when already loaded.
 *
 * Preconditions: ids are the entity's identity (an array keyed by column or
 * property name when composite).
 *
 * Thread-safety: repositories share the session's unit of work and
 * IdentityMap: request-scoped.
 *
 * Side effects: reads query the database; save() and remove() only stage.
 *
 * Example:
 *
 *     $order = $orders->get($id);
 *     $order->ship();
 *     $session->flush();
 *
 * References: ADR-003; SPEC-001 §5.1.
 *
 * @template T of Entity
 */
interface Repository
{
    /**
     * Finds a single entity by its primary key.
     *
     * Returns null instead of throwing — callers decide how to handle absence.
     * Use findOrFail() when absence is an exceptional condition.
     *
     * @return T|null
     */
    public function find(mixed $id): ?Entity;

    /**
     * Finds a single entity by primary key; throws if not found.
     *
     * @return T
     * @throws \KaririCode\ORM\Exception\EntityNotFoundException
     */
    /**
     * The entity, or EntityNotFoundException (Contract\Exception\NotFound) when none:
     * absence is a breach the caller asserted against (Spec V4.3.3 §9.3, E-036).
     */
    public function get(mixed $id): Entity;

    /** @deprecated 4.7.0 Use get(); removed in the next major. */
    public function findOrFail(mixed $id): Entity;

    /**
     * Returns all entities matching the given specification.
     *
     * @return list<T>
     */
    public function findAll(?Specification $specification = null): array;

    /**
     * Returns one entity matching the specification, or null.
     *
     * @return T|null
     */
    public function findOne(Specification $specification): ?Entity;

    /**
     * Cursor-based paginated result — avoids OFFSET performance degradation.
     *
     * @return \KaririCode\ORM\Pagination\CursorPage<T>
     */
    public function paginate(
        ?Specification $specification,
        int $limit,
        ?string $cursor = null,
    ): \KaririCode\ORM\Pagination\CursorPage;

    /**
     * Schedules the entity for INSERT or UPDATE on next flush().
     *
     * @param T $entity
     */
    public function save(Entity $entity): void;

    /**
     * Schedules the entity for DELETE on next flush().
     *
     * @param T $entity
     */
    public function remove(Entity $entity): void;

    /**
     * How many entities match the specification (all of them without one).
     */
    public function count(?Specification $specification = null): int;
}
