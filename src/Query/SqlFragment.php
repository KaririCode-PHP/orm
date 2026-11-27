<?php

declare(strict_types=1);

namespace KaririCode\ORM\Query;

// ── SqlFragment ──────────────────────────────────────────────────────

/**
 * Immutable pair of a SQL string and its PDO parameter bindings.
 *
 * All query construction in the ORM produces SqlFragments — never raw
 * string concatenation. This guarantees every value is PDO-parameterized
 * and injection-safe by construction (ADR-ORM-004 §2).
 *
 * Fragments are composable via merge():
 *
 *   $frag = SqlFragment::of('status = :status', ['status' => 'active'])
 *       ->merge(SqlFragment::of('AND created_at > :since', ['since' => $date]));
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
}
