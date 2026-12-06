<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Exception\HydrationException;
use KaririCode\ORM\Hydration\TypeConverter\TypeConverter;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\ColumnMetadata;
use KaririCode\ORM\Mapping\EmbeddedMetadata;
use KaririCode\ORM\Mapping\PropertyTypeResolver;

// ── ReadonlyHydrator ─────────────────────────────────────────────────

/**
 * Hydrates an entity from a raw DB row, respecting readonly properties.
 *
 * PHP 8.4 readonly properties cannot be assigned after construction. The
 * hydrator bypasses this restriction exclusively during hydration using
 * ReflectionProperty::setValue() on uninitialised properties — the only
 * officially supported mechanism for framework-level hydration without
 * resorting to clone tricks or generated proxies.
 *
 * The hydrator is stateless — all state lives in ClassMetadata and TypeRegistry.
 * Instantiation is O(1); only the first hydration of a given class incurs
 * Reflection overhead (ReflectionClass is cached per class-string).
 *
 * ARFA 1.3 §5.3: After hydration, the entity MUST be treated as immutable by
 * application code. The hydrator is the only code path allowed to write to
 * readonly properties.
 */
final class ReadonlyHydrator
{
    /** @var array<string, \ReflectionProperty> */
    private array $propertyCache = [];

    /** @var array<class-string, \ReflectionClass<object>> */
    private array $reflectionCache = [];

    public function __construct(
        private readonly TypeRegistry         $types,
        private readonly PropertyTypeResolver $typeResolver = new PropertyTypeResolver(),
    ) {}

    /**
     * Creates a new entity instance and populates it from the DB row.
     *
     * @param array<string, mixed> $row
     */
    public function hydrate(ClassMetadata $metadata, array $row): Entity
    {
        $ref    = $this->reflectionFor($metadata->class);
        $entity = $ref->newInstanceWithoutConstructor();

        // Write all PK columns — single col for simple PK, all cols for composite PK
        foreach ($metadata->allIdColumns() as $pkCol) {
            $this->writeColumn($ref, $entity, $pkCol, $row);
        }

        foreach ($metadata->columns as $col) {
            $this->writeColumn($ref, $entity, $col, $row);
        }

        foreach ($metadata->embedded as $emb) {
            $this->writeEmbedded($ref, $entity, $emb, $row);
        }

        return $entity;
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
        $ref = $this->reflectionFor($metadata->class);
        $row = [];

        // Primary key — single column for simple PK, all columns for composite PK
        foreach ($metadata->allIdColumns() as $pkCol) {
            $row[$pkCol->columnName] = $this->extractValue(
                $ref,
                $entity,
                $pkCol->propertyName,
                $pkCol->type,
            );
        }

        // Scalar columns
        foreach ($metadata->columns as $col) {
            $row[$col->columnName] = $this->extractValue(
                $ref,
                $entity,
                $col->propertyName,
                $col->type,
            );
        }

        // Embedded value objects
        foreach ($metadata->embedded as $emb) {
            $prop = $ref->getProperty($emb->propertyName);
            $vo = $prop->getValue($entity);

            if (!is_object($vo)) {
                continue;
            }

            $voRef = $this->reflectionFor($emb->class);
            foreach ($voRef->getProperties() as $voProp) {
                $colName  = $emb->prefix . $voProp->getName();
                $typeKey  = $this->resolvePropertyType($voProp);
                $row[$colName] = $this->converterFor($typeKey)->toDb($voProp->getValue($vo));
            }
        }

        return $row;
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * @template T of object
     * @param \ReflectionClass<T>  $ref
     * @param array<string, mixed> $row
     */
    private function writeColumn(
        \ReflectionClass $ref,
        Entity  $entity,
        ColumnMetadata   $col,
        array            $row,
    ): void {
        if (!array_key_exists($col->columnName, $row)) {
            return;
        }

        $rawValue = $row[$col->columnName];

        try {
            $phpValue = $this->converterFor($col->type)->toPHP($rawValue);
        } catch (HydrationException) {
            throw HydrationException::typeConversionFailed(
                $col->type,
                $rawValue,
                $ref->getName(),
                $col->propertyName,
            );
        }

        $prop = $this->propertyFor($ref, $col->propertyName);

        // Virtual (hook-only) properties have no backing store: writing throws (§9.2)
        if ($prop->isVirtual()) {
            return;
        }

        try {
            // setRawValue() bypasses set hooks: reconstitution never re-validates (E-041)
            $prop->setRawValue($entity, $phpValue);
        } catch (\TypeError) {
            // Converter output does not match the declared property type — a mapping
            // error (wrong #[Column] type), not a write-permission problem.
            throw HydrationException::typeConversionFailed(
                $col->type,
                $rawValue,
                $ref->getName(),
                $col->propertyName,
            );
        } catch (\Error) {
            throw HydrationException::propertyNotWritable($ref->getName(), $col->propertyName);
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
        $voRef   = $this->reflectionFor($emb->class);
        $vo      = $voRef->newInstanceWithoutConstructor();
        $hasData = false;

        foreach ($voRef->getProperties() as $voProp) {
            $colName = $emb->prefix . $voProp->getName();
            if (!array_key_exists($colName, $row)) {
                continue;
            }
            $hasData = true;
            $rawValue = $row[$colName];

            // Resolve type from PHP type hint — property names (e.g. "amount",
            // "currency") are NOT TypeRegistry keys. The PHP type (string, int,
            // float, DateTimeImmutable, etc.) maps correctly to the registry.
            $typeKey  = $this->resolvePropertyType($voProp);
            $phpValue = $this->converterFor($typeKey)->toPHP($rawValue);

            if (!$voProp->isVirtual()) {
                $voProp->setRawValue($vo, $phpValue);
            }
        }

        if (!$hasData && $emb->nullable) {
            $vo = null;
        }

        $this->propertyFor($ref, $emb->propertyName)->setRawValue($entity, $vo);
    }

    /**
     * @template T of object
     * @param \ReflectionClass<T> $ref
     */
    private function extractValue(
        \ReflectionClass $ref,
        Entity  $entity,
        string           $propertyName,
        string           $type,
    ): mixed {
        $prop = $this->propertyFor($ref, $propertyName);

        if ($prop->isVirtual()) {
            return null;
        }

        // A DB-generated identity (e.g. `public readonly int $id;`) is legitimately
        // uninitialized until INSERT reads it back — extract it as NULL.
        if (!$prop->isInitialized($entity)) {
            return null;
        }

        return $this->converterFor($type)->toDb($prop->getRawValue($entity));
    }

    /** Cached per class and property (§9.2: reflection is cached, not rebuilt per row). */
    /**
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
     * Returns the converter for a TypeRegistry key, registering enum converters
     * on first use. Used by BOTH hydrate() and extract(): extracting a new
     * entity before any row of its class was hydrated must not fail on enums.
     */
    private function converterFor(string $type): TypeConverter
    {
        if (!$this->types->has($type) && enum_exists($type)) {
            $this->types->registerEnum($type);
        }

        return $this->types->get($type);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return \ReflectionClass<T>
     */
    private function reflectionFor(string $class): \ReflectionClass
    {
        /** @var \ReflectionClass<T> $reflection */
        $reflection = $this->reflectionCache[$class] ??= new \ReflectionClass($class);

        return $reflection;
    }
}
