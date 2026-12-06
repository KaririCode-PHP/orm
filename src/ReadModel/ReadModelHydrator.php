<?php

declare(strict_types=1);

namespace KaririCode\ORM\ReadModel;

use KaririCode\ORM\Hydration\TypeConverter\ScalarValue;

// ── ReadModelHydrator ────────────────────────────────────────────────

/**
 * Hydrates ReadModel DTOs via constructor injection.
 *
 * Relies on PHP 8.0+ named arguments + constructor promotion. The DB column
 * names must match the constructor parameter names (camelCase → snake_case
 * conversion is applied automatically).
 *
 * Unlike ReadonlyHydrator, this class never uses ReflectionProperty::setValue
 * on readonly properties — it always goes through the constructor, which means
 * the DTO remains properly constructed and type-safe.
 *
 * No UoW tracking, no IdentityMap — purely stateless projection.
 */
final class ReadModelHydrator
{
    /** @var array<class-string, \ReflectionClass<object>> */
    private array $reflectionCache = [];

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
        /** @var \ReflectionClass<TItem> $reflection */
        $reflection = $this->reflectionCache[$class] ??= new \ReflectionClass($class);

        return $reflection;
    }

    private function toSnakeCase(string $name): string
    {
        return strtolower((string) preg_replace('/[A-Z]/', '_$0', lcfirst($name)));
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
            \DateTimeImmutable::class => new \DateTimeImmutable(ScalarValue::string($value, 'datetime')),
            default            => $value,
        };
    }
}
