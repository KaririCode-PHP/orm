<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration;

use KaririCode\ORM\Exception\TypeConversionFailedException;
use KaririCode\ORM\Exception\UnknownTypeException;
use KaririCode\ORM\Exception\PropertyNotWritableException;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Exception\HydrationException;
use KaririCode\ORM\Core\Hydration\TypeConverter\TypeConverter;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Mapping\EmbeddedMetadata;
use KaririCode\ORM\Core\Mapping\PropertyTypeResolver;

// ── ReadonlyHydrator ─────────────────────────────────────────────────

/**
 * Turns a database row into an entity and an entity back into a row of
 * database values: the only code that writes mapped properties, readonly
 * ones included.
 *
 * hydrate() creates the object without its constructor and sets the id,
 * column and embedded properties with ReflectionProperty::setRawValue(),
 * converting each value with the TypeRegistry (PHP type for embedded
 * properties). extract() is the inverse that UnitOfWork, SnapshotComparer
 * and BulkOperator use: an uninitialized property (a DB-generated id before
 * INSERT) and a virtual one extract as NULL. Enum converters are registered
 * on first use.
 *
 * Preconditions: the row's keys are column names; a column missing from the
 * row leaves its property unset. Constructors, property hooks with logic and
 * lifecycle callbacks do not run on hydration.
 *
 * Thread-safety: caches ReflectionClass and ReflectionProperty per class and
 * registers enum converters in the shared TypeRegistry; the caches are
 * deterministic. Ordered fields live only as long as their metadata.
 * No plan captures a converter, entity or database row.
 *
 * Side effects: may register converters in the TypeRegistry.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'users')]
 * final class User implements EntityContract
 * {
 *     #[Id] public readonly int $id;
 *     #[Column] public readonly string $email;
 * }
 *
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $meta = (new AttributeReader())->read(User::class);
 * $user = $hydrator->hydrate($meta, ['id' => '7', 'email' => 'ana@example.com']);
 *
 * assert($user->id === 7);
 * assert($hydrator->extract($meta, $user) === ['id' => 7, 'email' => 'ana@example.com']);
 * ```
 *
 * References: ADR-005; SPEC-001 §3.1, §14.
 *
 * @api
 */
final class ReadonlyHydrator
{
    /** @var array<string, \ReflectionProperty> */
    private array $propertyCache = [];

    /** @var array<class-string, \ReflectionClass<object>> */
    private array $reflectionCache = [];

    /** @var \WeakMap<ClassMetadata, list<array{ColumnMetadata, ?\ReflectionProperty, bool}>> */
    private \WeakMap $plans;

    public function __construct(
        private readonly TypeRegistry         $types,
        private readonly PropertyTypeResolver $typeResolver = new PropertyTypeResolver(),
    ) {
        /** @var \WeakMap<ClassMetadata, list<array{ColumnMetadata, ?\ReflectionProperty, bool}>> $plans */
        $plans = new \WeakMap();
        $this->plans = $plans;
    }

    /**
     * Creates a new entity instance and populates it from the DB row.
     *
     * @param array<string, mixed> $row
     */
    public function hydrate(ClassMetadata $metadata, array $row): Entity
    {
        if ($metadata->throughConstructor) {
            return $this->construct($metadata, $row);
        }
        $ref    = $this->reflectionFor($metadata->class);
        $entity = $ref->newInstanceWithoutConstructor();

        $fields = $this->plans[$metadata] ?? null;
        if ($fields === null) {
            $fields = $this->buildPlan($metadata, $ref);
        }
        foreach ($fields as [$col, $prop, $virtual]) {
            if (!array_key_exists($col->columnName, $row)) {
                continue;
            }
            // A missing mapping fails only when that column is actually read.
            $prop ??= $ref->getProperty($col->propertyName);
            $this->writeProperty(
                prop: $virtual ? null : $prop,
                entity: $entity,
                col: $col,
                value: $this->convertColumn(ref: $ref, col: $col, rawValue: $row[$col->columnName]),
            );
        }

        foreach ($metadata->embedded as $emb) {
            $this->writeEmbedded(ref: $ref, entity: $entity, emb: $emb, row: $row);
        }

        return $entity;
    }

    /** @param array<string, mixed> $target */
    private static function put(array &$target, string $name, mixed $value): void
    {
        if ($value !== null && !is_scalar($value) && !is_array($value) && !is_object($value)) {
            throw \KaririCode\ORM\Exception\ValueNotConvertibleException::byType('constructor');
        }
        $target[$name] = $value;
    }

    /** @param array<string, mixed> $row */
    private function construct(ClassMetadata $meta, array $row): Entity
    {
        $arguments = [];
        foreach ([...$meta->allIdColumns(), ...$meta->columns] as $column) {
            if (!array_key_exists($column->columnName, $row)) {
                throw \KaririCode\ORM\Exception\UnsafeConstructorMappingException::unsupported();
            }
            self::put(target: $arguments, name: $column->propertyName, value: $this->toPHP(type: $column->type, value: $row[$column->columnName], class: $meta->class, property: $column->propertyName));
        }

        return new ($meta->class)(...$arguments);
    }

    /**
     * Extracts a DB-ready row from an entity (inverse of hydrate).
     *
     * Used by UnitOfWork for snapshot comparison and INSERT / UPDATE generation.
     *
     * @return array<string, mixed>
     */
    public function extract(ClassMetadata $metadata, Entity $entity): array
    {
        if ($metadata->throughConstructor) {
            $columns = [...$metadata->allIdColumns(), ...$metadata->columns];
            $values = (array) $entity;
            $row = [];
            foreach ($columns as $column) {
                self::put(target: $row, name: $column->columnName, value: $this->converterFor($column->type)->toDb($values[$column->propertyName]));
            }

            return $row;
        }
        $ref = $this->reflectionFor($metadata->class);

        // Primary key (one column, or all of a composite PK), then the scalar columns
        $row = [];
        $fields = $this->plans[$metadata] ?? null;
        if ($fields === null) {
            $fields = $this->buildPlan($metadata, $ref);
        }
        foreach ($fields as [$col, $prop, $virtual]) {
            $prop ??= $ref->getProperty($col->propertyName);
            /** @psalm-suppress MixedAssignment A custom converter can return any DB value; the row intentionally stores mixed. */
            $row[$col->columnName] = $virtual || !$prop->isInitialized($entity)
                ? null
                : $this->converterFor($col->type)->toDb($prop->getRawValue($entity));
        }

        // Embedded value objects
        $embeddedColumns = [];
        foreach ($metadata->embedded as $emb) {
            $embeddedColumns[] = $this->embeddedColumns($emb, $ref->getProperty($emb->propertyName)->getValue($entity));
        }

        return $embeddedColumns === [] ? $row : array_merge($row, ...$embeddedColumns);
    }

    /**
     * The columns of the entity's embedded objects, "{prefix}{property}" for
     * every stored property of every embedded class, whether or not the entity
     * holds an object there: UnitOfWork writes them on INSERT and
     * SnapshotComparer compares them for UPDATE.
     *
     * @return list<string>
     */
    public function embeddedColumnNames(ClassMetadata $metadata): array
    {
        $names = [];
        foreach ($metadata->embedded as $emb) {
            foreach ($this->embeddedProperties($emb->class) as $prop) {
                $names[] = $emb->prefix . $prop->getName();
            }
        }

        return $names;
    }

    /**
     * The columns of an embedded value object, "{prefix}{property}" => DB value;
     * none when the entity holds no object there.
     *
     * @return array<string, mixed>
     */
    private function embeddedColumns(EmbeddedMetadata $emb, mixed $valueObject): array
    {
        if (!is_object($valueObject)) {
            return [];
        }

        $properties = $this->embeddedProperties($emb->class);

        return array_combine(
            array_map(static fn(\ReflectionProperty $prop): string => $emb->prefix . $prop->getName(), $properties),
            array_map(
                fn(\ReflectionProperty $prop): mixed => $this->converterFor($this->resolvePropertyType($prop))->toDb($prop->getValue($valueObject)),
                $properties,
            ),
        );
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * Preserve key order and defer absent properties for partial result sets.
     *
     * @template T of object
     * @param \ReflectionClass<T> $ref
     * @return list<array{ColumnMetadata, ?\ReflectionProperty, bool}>
     */
    private function buildPlan(ClassMetadata $metadata, \ReflectionClass $ref): array
    {
        $fields = [];
        foreach ([...$metadata->allIdColumns(), ...$metadata->columns] as $col) {
            $prop = $ref->hasProperty($col->propertyName) ? $ref->getProperty($col->propertyName) : null;
            $fields[] = [$col, $prop, $prop?->isVirtual() ?? false];
        }

        $this->plans[$metadata] = $fields;
        return $fields;
    }

    /**
     * The stored value converted for the column's property; a converter
     * failure is reported with the entity and property (5212).
     *
     * @template T of object
     * @param \ReflectionClass<T> $ref
     */
    private function convertColumn(\ReflectionClass $ref, ColumnMetadata $col, mixed $rawValue): mixed
    {
        try {
            return $this->converterFor($col->type)->toPHP($rawValue);
        } catch (HydrationException) {
            throw TypeConversionFailedException::storedValue(type: $col->type, value: $rawValue, class: $ref->getName(), property: $col->propertyName);
        }
    }

    private function toPHP(string $type, mixed $value, string $class, string $property): mixed
    {
        try {
            return $this->converterFor($type)->toPHP($value);
        } catch (UnknownTypeException $failure) {
            throw $failure; // no converter, whatever the value is
        } catch (HydrationException) {
            throw TypeConversionFailedException::storedValue(type: $type, value: $value, class: $class, property: $property);
        }
    }

    private function writeProperty(?\ReflectionProperty $prop, Entity $entity, ColumnMetadata $col, mixed $value): void
    {
        // Virtual (hook-only) properties have no backing store: writing throws (§9.2)
        if ($prop === null) {
            return;
        }

        try {
            // setRawValue() bypasses set hooks: reconstitution never re-validates (E-041)
            $prop->setRawValue($entity, $value);
        } catch (\TypeError) {
            // Converter output does not match the declared property type — a mapping
            // error (wrong #[Column] type), not a write-permission problem.
            throw TypeConversionFailedException::storedValue(
                type: $col->type,
                value: $value,
                class: $entity::class,
                property: $col->propertyName,
            );
        } catch (\Error) {
            throw PropertyNotWritableException::during($entity::class, $col->propertyName);
        }
    }

    /**
     * @template T of object
     * @param \ReflectionClass<T>  $ref
     * @param array<string, mixed> $row
     */
    private function writeEmbedded(
        \ReflectionClass $ref,
        Entity  $entity,
        EmbeddedMetadata $emb,
        array            $row,
    ): void {
        // The row's values of the object's columns, by property, for the columns the row has
        $columns = [];
        foreach ($this->embeddedProperties($emb->class) as $voProp) {
            $columns[$emb->prefix . $voProp->getName()] = $voProp->getName();
        }
        $present = array_intersect_key($columns, $row);
        $values  = array_combine(
            $present,
            array_map(static fn(string $colName): mixed => $row[$colName], array_keys($present)),
        );

        // A nullable embedded object is stored as all-NULL columns: read it back as no object
        if ($emb->nullable && array_filter($values, static fn(mixed $value): bool => $value !== null) === []) {
            $this->propertyFor($ref, $emb->propertyName)->setRawValue($entity, null);

            return;
        }

        $vo = $this->reflectionFor($emb->class)->newInstanceWithoutConstructor();
        foreach ($this->embeddedProperties($emb->class) as $voProp) {
            // The PHP type picks the converter: property names ("amount",
            // "currency") are not TypeRegistry keys.
            if (array_key_exists($voProp->getName(), $values)) {
                $voProp->setRawValue($vo, $this->toPHP(type: $this->resolvePropertyType($voProp), value: $values[$voProp->getName()], class: $emb->class, property: $voProp->getName()));
            }
        }

        $this->propertyFor($ref, $emb->propertyName)->setRawValue($entity, $vo);
    }

    /**
     * The properties of an embedded class that map to columns: static
     * properties belong to no object and virtual ones have no backing store.
     *
     * @param class-string $class
     * @return list<\ReflectionProperty>
     */
    private function embeddedProperties(string $class): array
    {
        return array_values(array_filter(
            $this->reflectionFor($class)->getProperties(),
            static fn(\ReflectionProperty $prop): bool => !$prop->isStatic() && !$prop->isVirtual(),
        ));
    }

    /**
     * Cached per class and property (§9.2: reflection is cached, not rebuilt per row).
     *
     * @template T of object
     * @param \ReflectionClass<T> $ref
     */
    private function propertyFor(\ReflectionClass $ref, string $name): \ReflectionProperty
    {
        return $this->propertyCache[$ref->getName() . '::' . $name] ??= $ref->getProperty($name);
    }

    private function resolvePropertyType(\ReflectionProperty $prop): string
    {
        return $this->typeResolver->resolve($prop);
    }

    /**
     * The converter of a TypeRegistry key; enum converters are registered
     * on first use. Used by BOTH hydrate() and extract(): extracting a new
     * entity before any row of its class was hydrated must not fail on enums.
     */
    private function converterFor(string $type): TypeConverter
    {
        // One registry lookup per value on a hit. Never freeze a replaceable converter in the plan.
        try {
            return $this->types->get($type);
        } catch (UnknownTypeException $failure) {
            if (!is_a(object_or_class: $type, class: \UnitEnum::class, allow_string: true)) {
                throw $failure;
            }
            $this->types->registerEnum($type);
            return $this->types->get($type);
        }
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return \ReflectionClass<T>
     */
    private function reflectionFor(string $class): \ReflectionClass
    {
        /** @var \ReflectionClass<T> $reflection The cache maps class-string to ReflectionClass<object>; neither analyser ties a key to the template of its value (E-077). */
        $reflection = $this->reflectionCache[$class] ??= new \ReflectionClass($class);

        return $reflection;
    }
}
