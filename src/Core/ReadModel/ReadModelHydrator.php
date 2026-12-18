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
 * Thread-safety: caches ReflectionClass per class only.
 *
 * Side effects: none.
 *
 * Example: `$views = $hydrator->hydrateAll(OrderSummary::class, $rows);`
 *
 * References: ADR-012.
 *
 * @api
 */
final class ReadModelHydrator
{
    /** @var array<class-string, \ReflectionClass<object>> */
    private array $reflectionCache = [];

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
        $ref  = $this->reflectionFor($class);
        $ctor = $ref->getConstructor();

        if ($ctor === null || $ctor->getNumberOfParameters() === 0) {
            return $ref->newInstance();
        }

        $params = $ctor->getParameters();
        $args   = array_combine(
            array_map(static fn(\ReflectionParameter $param): string => $param->getName(), $params),
            array_map(fn(\ReflectionParameter $param): mixed => $this->coerce($this->argumentFor($row, $param), $param), $params),
        );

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
     * The row value for a constructor parameter, under its snake_case or its
     * own name; a missing or null value takes the parameter's default when
     * it has one.
     *
     * @param array<string, mixed> $row
     */
    private function argumentFor(array $row, \ReflectionParameter $param): mixed
    {
        $name = $param->getName();

        return $row[$this->toSnakeCase($name)] ?? $row[$name]
            ?? ($param->isDefaultValueAvailable() ? $param->getDefaultValue() : null);
    }

    private function coerce(mixed $value, \ReflectionParameter $param): mixed
    {
        if ($value === null) {
            return null;
        }

        $type = $param->getType();
        if (!$type instanceof \ReflectionNamedType) {
            return $value;
        }

        return match ($type->getName()) {
            'int'              => (int) ScalarValue::scalar($value, 'int'),
            'float'            => (float) ScalarValue::scalar($value, 'float'),
            'bool'             => (bool) $value,
            'string'           => ScalarValue::string($value, 'string'),
            \DateTimeImmutable::class => $this->dates->toPHP($value),
            default            => $value,
        };
    }
}
