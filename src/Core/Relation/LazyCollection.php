<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Relation;

use KaririCode\ORM\Contract\Entity;

// ── LazyCollection ───────────────────────────────────────────────────

/**
 * The related entities of a lazy has_many or many_to_many relation, selected
 * on first use: iteration, count(), an offset, or toList().
 *
 * RelationLoader puts one in a lazy to-many property whose type accepts it
 * (iterable, Countable, Traversable, ArrayAccess, untyped). Until it is
 * used nothing is read; then the related entities are loaded once, through
 * the IdentityMap and the unit of work, like an eager load of one parent.
 * Entities added or unset by offset change the loaded list.
 *
 * Preconditions: the parent is managed by the session whose loader built it.
 *
 * Thread-safety: per instance; not shared between sessions.
 *
 * Side effects: one query on first use.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Relation\LazyCollection;
 *
 * $queries = 0;
 * $comments = new LazyCollection(function () use (&$queries): array {
 *     ++$queries;   // in an entity, this is the SELECT
 *     return ['Great post', 'Thanks'];
 * });
 * assert(!$comments->isLoaded() && $queries === 0);
 *
 * assert(count($comments) === 2 && $comments[0] === 'Great post' && $queries === 1);
 * ```
 *
 * References: ADR-018; SPEC-001 §8.2; Doctrine ORM 3.7, Extra Lazy
 * Associations ("populated the first time its accessed").
 *
 * @template T of Entity
 * @implements \IteratorAggregate<int, T>
 * @implements \ArrayAccess<int, T>
 *
 * @api
 */
final class LazyCollection implements \IteratorAggregate, \Countable, \ArrayAccess
{
    /** @var list<T>|null null until the first use */
    private ?array $items = null;

    /** @param \Closure(): list<T> $loader */
    public function __construct(private readonly \Closure $loader) {}

    public function isLoaded(): bool
    {
        return $this->items !== null;
    }

    /** @return list<T> */
    public function toList(): array
    {
        return $this->items ??= ($this->loader)();
    }

    /** @return \ArrayIterator<int, T> */
    #[\Override]
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->toList());
    }

    #[\Override]
    public function count(): int
    {
        return count($this->toList());
    }

    #[\Override]
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->toList()[$offset]);
    }

    /** @return T|null */
    #[\Override]
    public function offsetGet(mixed $offset): mixed
    {
        return is_int($offset) ? $this->toList()[$offset] ?? null : null;
    }

    /** @param T $value */
    #[\Override]
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $items = $this->toList();
        if (is_int($offset)) {
            $items[$offset] = $value;
        } else {
            $items[] = $value;
        }
        $this->items = array_values($items);
    }

    #[\Override]
    public function offsetUnset(mixed $offset): void
    {
        $items = $this->toList();
        unset($items[$offset]);
        $this->items = array_values($items);
    }
}
