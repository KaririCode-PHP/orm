<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Query;

use KaririCode\ORM\Exception\UnsafeQueryException;

// ── SqlFragment ──────────────────────────────────────────────────────

/**
 * A piece of SQL with its bindings, the unit every query builder in the ORM
 * produces and composes.
 *
 * merge() joins two fragments with a space and merges their bindings, the
 * right one winning on a duplicate name, so composed fragments must use
 * distinct placeholder names. Values travel as bindings; the SQL text
 * itself is trusted.
 *
 * Preconditions: callers that build the SQL text from input validate it as
 * identifiers first (QueryBuilder does).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Query\SqlFragment;
 *
 * $where = SqlFragment::of('status = :s', ['s' => 'open'])
 *     ->merge(SqlFragment::of('AND total > :t', ['t' => 100]));
 *
 * assert($where->sql === 'status = :s AND total > :t');
 * assert($where->bindings === ['s' => 'open', 't' => 100]);
 * ```
 *
 * References: ADR-004; SPEC-001 §7.2.
 *
 * @api
 */
final class SqlFragment
{
    /** @param array<string, mixed> $bindings */
    private function __construct(
        public readonly string $sql,
        public readonly array $bindings,
    ) {}

    /** @param array<string, mixed> $bindings */
    public static function of(string $sql, array $bindings = []): self
    {
        return new self($sql, $bindings);
    }

    public static function empty(): self
    {
        return new self('', []);
    }

    /**
     * Appends another fragment, merging bindings.
     *
     * Duplicate binding keys in $other override those in $this — callers
     * must use unique parameter names across composed fragments.
     */
    public function merge(self $other): self
    {
        if ($other->sql === '') {
            return $this;
        }

        $glue = $this->sql !== '' ? ' ' : '';

        return new self(
            $this->sql . $glue . $other->sql,
            array_merge($this->bindings, $other->bindings),
        );
    }

    public function isEmpty(): bool
    {
        return $this->sql === '';
    }

    /**
     * The bindings of two conditions of one statement. A name that stands for
     * two values is refused: both conditions would compare with the second.
     *
     * @template K of array-key
     *
     * @param array<K, mixed> $left
     * @param array<K, mixed> $right
     * @return array<K, mixed>
     *
     * @internal for the specifications and queries that put conditions together
     */
    public static function bindingsOf(array $left, array $right): array
    {
        /** @var mixed $value */
        foreach (array_intersect_key($left, $right) as $name => $value) {
            if (is_string($name) && $value !== $right[$name]) {
                throw UnsafeQueryException::bindingCollision();
            }
        }

        return array_merge($left, $right);
    }
}
