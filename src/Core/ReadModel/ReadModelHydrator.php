<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\ReadModel;

use KaririCode\ORM\Core\Hydration\TypeConverter\DateTimeImmutableConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\ScalarValue;

// ── ReadModelHydrator ────────────────────────────────────────────────

/**
 * Builds ReadModel DTOs from query rows through their constructor, never by
 * writing properties.
 *
 * Each constructor parameter takes the row's value under its snake_case
 * name, then under its own name; a missing or null value takes the
 * parameter's default, or null. int, float, bool, string and
 * DateTimeImmutable parameters are converted, dates by the entity
 * converter (stored text read as UTC); other types get the raw value
 * (enums included).
 *
 * Preconditions: a parameter that is neither nullable nor defaulted needs
 * its column in the row, or the constructor throws a TypeError.
 *
 * Thread-safety: caches class and constructor descriptors only. Rows,
 * instances and evaluated defaults never enter the cache.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\ReadModel\ReadModel;
 * use KaririCode\ORM\Core\ReadModel\ReadModelHydrator;
 *
 * final readonly class Signup implements ReadModel
 * {
 *     public function __construct(public string $email, public DateTimeImmutable $createdAt) {}
 * }
 *
 * $rows = [['email' => 'ana@example.com', 'created_at' => '2026-12-06 10:00:00.000000']];
 * $signups = (new ReadModelHydrator())->hydrateAll(Signup::class, $rows);
 *
 * assert($signups[0]->createdAt->format('Y-m-d H:i') === '2026-12-06 10:00');
 * ```
 *
 * References: ADR-012.
 *
 * @api
 */
final class ReadModelHydrator
{
    /** @var array<class-string, \ReflectionClass<object>> */
    private array $reflectionCache = [];

    /** @var array<class-string, array<string, array{string, string, \ReflectionParameter, ?string}>> */
    private array $plans = [];

    public function __construct(
        private readonly DateTimeImmutableConverter $dates = new DateTimeImmutableConverter(),
    ) {}

    /**
     * Hydrates a single read model from a DB row.
     *
     * @template TItem of ReadModel
     * @param class-string<TItem>      $class
     * @param array<string, mixed> $row
     * @return TItem
     */
    public function hydrate(string $class, array $row): ReadModel
    {
        $ref = $this->reflectionFor($class);
        $plan = $this->plans[$class] ??= $this->buildPlan($ref);
        if ($plan === []) {
            return $ref->newInstance();
        }
        // array_map preserves the argument names of a single input array.
        $args = array_map(function (array $field) use ($row): mixed {
            [$name, $column, $param, $type] = $field;
            return $this->coerce(
                $row[$column] ?? $row[$name] ?? ($param->isDefaultValueAvailable() ? $param->getDefaultValue() : null),
                $type,
            );
        }, $plan);

        return $ref->newInstanceArgs($args);
    }

    /**
     * Hydrates multiple rows into a list of read models.
     *
     * @template TItem of ReadModel
     * @param class-string<TItem>              $class
     * @param list<array<string, mixed>>   $rows
     * @return list<TItem>
     */
    public function hydrateAll(string $class, array $rows): array
    {
        return array_map(fn(array $row) => $this->hydrate($class, $row), $rows);
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * @template TItem of object
     * @param class-string<TItem> $class
     * @return \ReflectionClass<TItem>
     */
    private function reflectionFor(string $class): \ReflectionClass
    {
        /** @var \ReflectionClass<TItem> $reflection The cache maps class-string to ReflectionClass<object>; neither analyser ties a key to the template of its value (E-077). */
        $reflection = $this->reflectionCache[$class] ??= new \ReflectionClass($class);

        return $reflection;
    }

    private function toSnakeCase(string $name): string
    {
        return strtolower((string) preg_replace(pattern: '/[A-Z]/', replacement: '_$0', subject: lcfirst($name)));
    }

    /**
     * @template T of ReadModel
     * @param \ReflectionClass<T> $ref
     * @return array<string, array{string, string, \ReflectionParameter, ?string}>
     */
    private function buildPlan(\ReflectionClass $ref): array
    {
        $plan = [];
        foreach ($ref->getConstructor()?->getParameters() ?? [] as $param) {
            $name = $param->getName();
            $type = $param->getType();
            $plan[$name] = [$name, $this->toSnakeCase($name), $param, $type instanceof \ReflectionNamedType ? $type->getName() : null];
        }
        return $plan;
    }

    private function coerce(mixed $value, ?string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'int'              => (int) ScalarValue::scalar($value, 'int'),
            'float'            => (float) ScalarValue::scalar($value, 'float'),
            'bool'             => (bool) $value,
            'string'           => ScalarValue::string($value, 'string'),
            \DateTimeImmutable::class => $this->dates->toPHP($value),
            default            => $value,
        };
    }
}
