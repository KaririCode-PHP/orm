<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── Repository ───────────────────────────────────────────────────────

/**
 * Base contract for all ORM repositories.
 *
 * Repositories are the only public persistence surface — application code
 * never touches the Session directly (ADR-ORM-003 §2).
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
     * Returns the entity or throws EntityNotFoundException (Contract\Exception\NotFound):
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
     * Returns the total count matching the specification.
     */
    public function count(?Specification $specification = null): int;
}
