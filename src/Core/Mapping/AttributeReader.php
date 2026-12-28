<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Mapping;

use KaririCode\ORM\Exception\UnsafeConstructorMappingException;
use KaririCode\ORM\Exception\UnknownIndexColumnException;
use KaririCode\ORM\Exception\UnknownIdStrategyException;
use KaririCode\ORM\Exception\RootOnlyAttributeException;
use KaririCode\ORM\Exception\NotAnEntityException;
use KaririCode\ORM\Exception\MissingIdPropertyException;
use KaririCode\ORM\Exception\MissingEntityAttributeException;
use KaririCode\ORM\Exception\InvalidRelationOptionException;
use KaririCode\ORM\Exception\InvalidDiscriminatorMapException;
use KaririCode\ORM\Exception\InvalidAllocationSizeException;
use KaririCode\ORM\Exception\InheritedPrivatePropertyException;
use KaririCode\ORM\Exception\CacheableTenantScopedException;
use KaririCode\ORM\Exception\AmbiguousIdException;
use KaririCode\ORM\Attribute\Auditable;
use KaririCode\ORM\Attribute\Cacheable;
use KaririCode\ORM\Attribute\Column;
use KaririCode\ORM\Attribute\CompositeId;
use KaririCode\ORM\Attribute\Discriminator;
use KaririCode\ORM\Attribute\Embedded;
use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Attribute\Index;
use KaririCode\ORM\Attribute\PostLoad;
use KaririCode\ORM\Attribute\PostPersist;
use KaririCode\ORM\Attribute\PostRemove;
use KaririCode\ORM\Attribute\PostUpdate;
use KaririCode\ORM\Attribute\PrePersist;
use KaririCode\ORM\Attribute\PreRemove;
use KaririCode\ORM\Attribute\PreUpdate;
use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Attribute\SoftDeletable;
use KaririCode\ORM\Attribute\Version;
use KaririCode\ORM\Contract\Entity as EntityContract;
use KaririCode\ORM\Core\Relation\RelationLoadMode;

// ── AttributeReader ──────────────────────────────────────────────────

/**
 * Builds the ClassMetadata of an entity class from its attributes: the only
 * mapping source (no XML, YAML or DSL).
 *
 * It reads #[Entity], the id (#[Id] or #[CompositeId]), #[Column],
 * #[Embedded], #[Relation], #[Version], #[SoftDeletable], #[Cacheable],
 * #[Auditable], #[Discriminator], #[Index] and the lifecycle callback
 * attributes on public methods. Column names default to the property name
 * in snake_case and types to PropertyTypeResolver's inference; a #[Version]
 * property gets a synthesized column when it has no #[Column].
 *
 * A class below a root that declares #[Entity] and #[Discriminator] is a
 * subclass of that single-table hierarchy: it takes the root's table and
 * class-level options, and maps its own properties and the inherited ones.
 * The root alone declares #[Entity], #[Discriminator], #[SoftDeletable] and
 * #[Cacheable] (5351), no parent may keep a mapped property private, which
 * reflection hides from its subclasses (5350), and every concrete class has
 * a value in the map (5206).
 *
 * Preconditions: the class, or its hierarchy's root, carries #[Entity]; the
 * class implements Contract\Entity and has one #[Id] or several
 * #[CompositeId] (MissingEntityAttributeException, 5210, 5202, 5203 otherwise).
 *
 * Thread-safety: stateless; MetadataRegistry caches what it returns.
 *
 * Side effects: none; reflection only.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public DateTimeImmutable $placedAt;
 * }
 *
 * $meta = (new AttributeReader())->read(Order::class);
 *
 * $column = $meta->columns[0];
 *
 * assert($column->columnName === 'placed_at' && $column->type === 'datetime_immutable');
 * ```
 *
 * References: ADR-001, ADR-018; SPEC-001 §3.1, §3.4.
 *
 * @api
 */
final class AttributeReader
{
    public function __construct(
        private readonly PropertyTypeResolver $typeResolver = new PropertyTypeResolver(),
    ) {}

    /** Attributes of the table a single-table hierarchy shares: its root declares them. */
    private const ROOT_ONLY_ATTRS = [Entity::class, Discriminator::class, SoftDeletable::class, Cacheable::class];

    private const LIFECYCLE_ATTRS = [
        'prePersist'  => PrePersist::class,
        'postPersist' => PostPersist::class,
        'preUpdate'   => PreUpdate::class,
        'postUpdate'  => PostUpdate::class,
        'preRemove'   => PreRemove::class,
        'postRemove'  => PostRemove::class,
        'postLoad'    => PostLoad::class,
    ];

    /** @param class-string $class */
    public function read(string $class): ClassMetadata
    {
        $ref = new \ReflectionClass($class);

        // A class below a #[Discriminator] root lives in the root's table: Single Table Inheritance
        $root          = self::inheritanceRootOf($ref);
        $entityAttr    = $this->requireAttribute(ref: $root ?? $ref, attrClass: Entity::class, entityClass: $class);
        $discriminator = $this->readDiscriminator($root ?? $ref);
        if (!is_a(object_or_class: $class, class: EntityContract::class, allow_string: true)) {
            throw NotAnEntityException::on($class);
        }
        self::checkHierarchy(ref: $ref, root: $root, discriminator: $discriminator);
        // A subclass shares its root's table-level options; it may audit apart
        $softDeleteAttr = $this->optionalClassAttribute($root ?? $ref, SoftDeletable::class);
        $cacheAttr      = $this->cacheAttribute(ref: $root ?? $ref, rlsEnabled: $entityAttr->rlsEnabled);
        $auditableAttr  = $this->classAttribute(ref: $ref, root: $root, attrClass: Auditable::class);
        $version        = $this->readVersionColumn($ref);

        $compositeIdCols = $this->readCompositeIdColumns($ref);
        $idColumn        = $compositeIdCols !== []
            ? $compositeIdCols[0]
            : $this->readIdColumn($ref, $class);

        $promotion = $this->optionalClassAttribute($ref, \KaririCode\ORM\Attribute\MapPromoted::class);
        $columns = $this->withVersionColumn(columns: $this->readColumns($ref, $promotion !== null), version: $version);

        $embedded        = $this->readEmbedded($ref);
        $embeddedColumns = array_merge(...array_map(
            fn(EmbeddedMetadata $e): array => $this->embeddedColumns(class: $e->class, prefix: $e->prefix, nullable: $e->nullable),
            $embedded,
        ));

        $meta = new ClassMetadata(
            class: $class,
            table: $entityAttr->table,
            schema: $entityAttr->schema,
            rlsEnabled: $entityAttr->rlsEnabled,
            readOnly: $entityAttr->readOnly,
            idColumn: $idColumn,
            columns: $columns,
            relations: $this->readRelations($ref),
            embedded: $embedded,
            lifecycleCallbacks: $this->readLifecycleCallbacks($ref),
            discriminator: $discriminator,
            softDeleteColumn: $softDeleteAttr?->column,
            versionProperty: $version[0] ?? null,
            versionColumn: $version[1] ?? null,
            cacheRegion: $cacheAttr?->region,
            cacheTtl: $cacheAttr?->ttl,
            softDeleteCascade: $softDeleteAttr->cascade ?? [],
            auditable: $auditableAttr,
            compositeIdColumns: $compositeIdCols,
            indexes: $this->readIndexes(ref: $ref, table: $entityAttr->table, mapped: [$idColumn, ...$compositeIdCols, ...$columns, ...$embeddedColumns]),
            embeddedColumns: $embeddedColumns,
            inheritanceRoot: $root?->getName(),
            throughConstructor: $this->constructorEnabled($promotion),
        );
        $this->validateConstructor($ref, $meta);

        return $meta;
    }

    private function constructorEnabled(?\KaririCode\ORM\Attribute\MapPromoted $promotion): bool
    {
        return $promotion->throughConstructor ?? false;
    }

    /** @param \ReflectionClass<object> $ref */
    private function validateConstructor(\ReflectionClass $ref, ClassMetadata $meta): void
    {
        if (!$meta->throughConstructor) {
            return;
        }
        $constructor = $ref->getConstructor();
        if (!$ref->isReadOnly() || !$ref->isFinal() || $constructor === null || !$constructor->isPublic()) {
            throw UnsafeConstructorMappingException::unsupported();
        }
        if ($meta->relations !== [] || $meta->embedded !== [] || $meta->idColumn->idStrategy !== 'assigned' || $meta->hasOptimisticLock()) {
            throw UnsafeConstructorMappingException::unsupported();
        }

        $this->validateParameters(ref: $ref, meta: $meta, count: $constructor->getNumberOfParameters());
    }

    /** @param \ReflectionClass<object> $ref */
    private function validateParameters(\ReflectionClass $ref, ClassMetadata $meta, int $count): void
    {
        $mapped = [...$meta->allIdColumns(), ...$meta->columns];
        if (count($mapped) !== $count) {
            throw UnsafeConstructorMappingException::unsupported();
        }
        foreach ($mapped as $column) {
            $property = $ref->getProperty($column->propertyName);
            if (!$property->isPublic() || !$property->isPromoted()) {
                throw UnsafeConstructorMappingException::unsupported();
            }
        }
    }

    /**
     * Ensure the #[Version] property is hydrated and snapshotted. If the
     * developer did not also annotate it with #[Column], it would otherwise
     * be absent from $columns and never written from the DB row — leaving the
     * in-memory version at its default (0) and breaking optimistic locking.
     * A non-updatable, non-insertable column is synthesized so ReadonlyHydrator
     * writes it from the row, SnapshotComparer ignores it, and executeInsert
     * sets version = 0 through its own path.
     *
     * @param list<ColumnMetadata>     $columns
     * @param array{string, string}|null $version property and column
     * @return list<ColumnMetadata>
     */
    private function withVersionColumn(array $columns, ?array $version): array
    {
        if ($version === null || $this->columnsContain($columns, $version[1])) {
            return $columns;
        }

        return [...$columns, new ColumnMetadata(
            propertyName: $version[0],
            columnName: $version[1],
            type: 'int',
            nullable: false,
            insertable: false,
            updatable: false,
            generated: false,
        )];
    }

    /**
     * The class's own attribute, or its single-table root's.
     *
     * @template T of object
     * @param \ReflectionClass<object>      $ref
     * @param \ReflectionClass<object>|null $root
     * @param class-string<T>               $attrClass
     * @return T|null
     */
    private function classAttribute(\ReflectionClass $ref, ?\ReflectionClass $root, string $attrClass): ?object
    {
        return $this->optionalClassAttribute($ref, $attrClass) ?? ($root !== null ? $this->optionalClassAttribute($root, $attrClass) : null);
    }

    /**
     * The #[Cacheable], refused on a tenant-scoped entity: the cache is keyed
     * by class and id, and a tenant-scoped row depends on the tenant.
     *
     * @param \ReflectionClass<object> $ref
     */
    private function cacheAttribute(\ReflectionClass $ref, bool $rlsEnabled): ?Cacheable
    {
        $cacheable = $this->optionalClassAttribute($ref, Cacheable::class);
        if ($cacheable !== null && $rlsEnabled) {
            throw CacheableTenantScopedException::on($ref->getName());
        }

        return $cacheable;
    }

    /**
     * The farthest ancestor that declares #[Entity] and #[Discriminator], of
     * which $ref is then a subclass in the same table; null otherwise. The
     * farthest, so a class between them that declares both is refused by
     * checkSubclass() rather than taken for the root.
     *
     * @param \ReflectionClass<object> $ref
     * @return \ReflectionClass<object>|null
     */
    private static function inheritanceRootOf(\ReflectionClass $ref): ?\ReflectionClass
    {
        $root = null;
        for ($parent = $ref->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
            if ($parent->getAttributes(Discriminator::class) !== [] && $parent->getAttributes(Entity::class) !== []) {
                $root = $parent;
            }
        }

        return $root;
    }

    /**
     * A class of a single-table hierarchy: a subclass structured as one
     * (checkSubclass()), then the map (checkDiscriminatorMap()).
     *
     * @param \ReflectionClass<object>      $ref
     * @param \ReflectionClass<object>|null $root
     */
    private static function checkHierarchy(\ReflectionClass $ref, ?\ReflectionClass $root, ?DiscriminatorMetadata $discriminator): void
    {
        if ($root !== null) {
            self::checkSubclass(ref: $ref, root: $root);
        }
        self::checkDiscriminatorMap(ref: $ref, discriminator: $discriminator);
    }

    /**
     * A single-table subclass and the classes between it and its root declare
     * no attribute only the root may (5351), and none of its parents keeps a
     * mapped property private, which reflection hides from it (5350).
     *
     * @param \ReflectionClass<object> $ref
     * @param \ReflectionClass<object> $root
     */
    private static function checkSubclass(\ReflectionClass $ref, \ReflectionClass $root): void
    {
        $below = [];
        for ($class = $ref; $class !== false && $class->getName() !== $root->getName(); $class = $class->getParentClass()) {
            $below[] = $class;
        }

        foreach ($below as $class) {
            $declared = array_values(array_filter(self::ROOT_ONLY_ATTRS, static fn(string $attr): bool => $class->getAttributes($attr) !== []));
            if ($declared !== []) {
                throw RootOnlyAttributeException::declaredBy(class: $ref->getName(), attribute: (new \ReflectionClass($declared[0]))->getShortName());
            }
        }

        foreach ([...array_slice($below, 1), $root] as $parent) {
            self::checkNoPrivateMappedProperty(subclass: $ref->getName(), parent: $parent);
        }
    }

    /** @param \ReflectionClass<object> $parent */
    private static function checkNoPrivateMappedProperty(string $subclass, \ReflectionClass $parent): void
    {
        foreach ($parent->getProperties(\ReflectionProperty::IS_PRIVATE) as $prop) {
            $mapped = array_filter($prop->getAttributes(), static fn(\ReflectionAttribute $attr): bool => str_starts_with($attr->getName(), 'KaririCode\\ORM\\Attribute\\'));
            if ($mapped !== []) {
                throw InheritedPrivatePropertyException::named(class: $subclass, property: $prop->getName());
            }
        }
    }

    /**
     * A hierarchy's map names only its own classes, and every concrete class
     * read has a value in it (InvalidDiscriminatorMapException).
     *
     * @param \ReflectionClass<object> $ref
     */
    private static function checkDiscriminatorMap(\ReflectionClass $ref, ?DiscriminatorMetadata $discriminator): void
    {
        if ($discriminator === null) {
            return;
        }

        foreach ($discriminator->map as $value => $mapped) {
            if (!is_a(object_or_class: $mapped, class: $discriminator->rootClass, allow_string: true)) {
                throw InvalidDiscriminatorMapException::atKey(class: $ref->getName(), key: strval($value));
            }
        }

        if (!$ref->isAbstract() && $discriminator->resolveValue($ref->getName()) === null) {
            throw InvalidDiscriminatorMapException::atKey(class: $ref->getName(), key: $ref->getShortName());
        }
    }

    /**
     * The #[Index] declarations, each column checked against the mapped ones
     * (the soft-delete and version columns and the embedded ones included).
     *
     * @param \ReflectionClass<object> $ref
     * @param list<ColumnMetadata>     $mapped
     * @return list<IndexMetadata>
     */
    private function readIndexes(\ReflectionClass $ref, string $table, array $mapped): array
    {
        $known = array_map(static fn(ColumnMetadata $c): string => $c->columnName, $mapped);
        $softDelete = $this->optionalClassAttribute($ref, SoftDeletable::class);
        if ($softDelete !== null) {
            $known[] = $softDelete->column;
        }

        $indexes = [];
        foreach ($ref->getAttributes(Index::class) as $attribute) {
            $index = $attribute->newInstance();
            foreach ($index->columns as $column) {
                if (!in_array(needle: $column, haystack: $known, strict: true)) {
                    throw UnknownIndexColumnException::named(class: $ref->getName(), column: $column);
                }
            }
            $indexes[] = new IndexMetadata(
                name: $index->name ?? IndexMetadata::named(table: $table, columns: $index->columns, unique: $index->unique),
                columns: $index->columns,
                unique: $index->unique,
                type: $index->type,
            );
        }

        return $indexes;
    }

    /** @param list<ColumnMetadata> $columns */
    private function columnsContain(array $columns, string $columnName): bool
    {
        foreach ($columns as $col) {
            if ($col->columnName === $columnName) {
                return true;
            }
        }
        return false;
    }

    // ── Private helpers ──────────────────────────────────────────────────

    /**
     * @template T of object
     * @param class-string<T> $attrClass
     * @return T
     * @param \ReflectionClass<object> $ref
     */
    private function requireAttribute(\ReflectionClass $ref, string $attrClass, string $entityClass): object
    {
        $attrs = $ref->getAttributes($attrClass);
        if ($attrs === []) {
            throw MissingEntityAttributeException::on($entityClass);
        }
        return $attrs[0]->newInstance();
    }

    /**
     * @template T of object
     * @param class-string<T> $attrClass
     * @return T|null
     * @param \ReflectionClass<object> $ref
     */
    private function optionalClassAttribute(\ReflectionClass $ref, string $attrClass): ?object
    {
        $attrs = $ref->getAttributes($attrClass);
        return $attrs !== [] ? $attrs[0]->newInstance() : null;
    }

    /**
     * Returns [phpPropertyName, columnName] for the #[Version]-annotated property,
     * or null if no property carries #[Version].
     *
     * @return array{string, string}|null
     * @param \ReflectionClass<object> $ref
     */
    private function readVersionColumn(\ReflectionClass $ref): ?array
    {
        foreach ($ref->getProperties() as $prop) {
            $attrs = $prop->getAttributes(Version::class);
            if ($attrs === []) {
                continue;
            }
            $versionAttr = $attrs[0]->newInstance();
            return [$prop->getName(), $versionAttr->column];
        }
        return null;
    }

    /**
     * @param \ReflectionClass<object> $ref
     */
    private function readIdColumn(\ReflectionClass $ref, string $class): ColumnMetadata
    {
        $idColumns = [];

        foreach ($ref->getProperties() as $prop) {
            $idAttrs = $prop->getAttributes(Id::class);
            if ($idAttrs === []) {
                continue;
            }

            $idAttr  = $idAttrs[0]->newInstance();
            $colAttr = $this->columnAttrFor($prop);
            self::checkIdStrategy(idAttr: $idAttr, class: $class);

            $idColumns[] = new ColumnMetadata(
                propertyName: $prop->getName(),
                columnName: $colAttr->name ?? $this->toSnakeCase($prop->getName()),
                type: $colAttr->type ?? $this->typeResolver->resolve($prop),
                nullable: false,
                insertable: true,
                updatable: false,
                generated: $idAttr->strategy === 'identity',
                isId: true,
                idStrategy: $idAttr->strategy,
                sequenceName: $idAttr->sequenceName,
                allocationSize: $idAttr->allocationSize,
            );
        }

        if (count($idColumns) === 0) {
            throw MissingIdPropertyException::on($class);
        }
        // Guard: if > 1 #[Id] found, developer should use #[CompositeId] instead
        if (count($idColumns) > 1) {
            throw AmbiguousIdException::on($class);
        }

        return $idColumns[0];
    }

    /** A strategy outside Id's three and an allocation size below 1 are refused here, not at the first INSERT. */
    private static function checkIdStrategy(Id $idAttr, string $class): void
    {
        if (!in_array(needle: $idAttr->strategy, haystack: [Id::ASSIGNED, Id::IDENTITY, Id::SEQUENCE], strict: true)) {
            throw UnknownIdStrategyException::on($class);
        }

        if ($idAttr->allocationSize < 1) {
            throw InvalidAllocationSizeException::on($class);
        }
    }

    /**
     * Reads all #[CompositeId]-annotated properties in declaration order.
     * Returns an empty list for entities with a single #[Id].
     *
     * @return list<ColumnMetadata>
     * @param \ReflectionClass<object> $ref
     */
    private function readCompositeIdColumns(\ReflectionClass $ref): array
    {
        $cols = [];

        foreach ($ref->getProperties() as $prop) {
            $attrs = $prop->getAttributes(CompositeId::class);
            if ($attrs === []) {
                continue;
            }

            $attr  = $attrs[0]->newInstance();
            $cols[] = new ColumnMetadata(
                propertyName: $prop->getName(),
                columnName: $attr->name ?? $this->toSnakeCase($prop->getName()),
                type: $attr->type,
                nullable: $attr->nullable,
                insertable: $attr->insertable,
                updatable: false,  // PK columns are never updatable
                generated: false,
                isId: true,
                idStrategy: 'assigned',
            );
        }

        return $cols;
    }

    /**
     * The #[Column] properties; #[Id], #[CompositeId], #[Relation] and
     * #[Embedded] properties are read by their own readers.
     *
     * @param \ReflectionClass<object> $ref
     * @return list<ColumnMetadata>
     */
    private function readColumns(\ReflectionClass $ref, bool $mapPromoted): array
    {
        $columns = [];

        foreach ($ref->getProperties() as $prop) {
            if ($prop->getAttributes(Id::class)          !== []) {
                continue;
            }
            if ($prop->getAttributes(CompositeId::class) !== []) {
                continue;
            }
            if ($prop->getAttributes(Relation::class)    !== []) {
                continue;
            }
            if ($prop->getAttributes(Embedded::class)    !== []) {
                continue;
            }

            $col = $this->columnAttrFor($prop) ?? $this->promotedColumn($prop, $mapPromoted);
            if ($col === null) {
                continue;
            }

            $columns[] = new ColumnMetadata(
                propertyName: $prop->getName(),
                columnName: $col->name ?? $this->toSnakeCase($prop->getName()),
                type: $col->type ?? $this->typeResolver->resolve($prop),
                nullable: $col->nullable,
                insertable: $col->insertable,
                updatable: $col->updatable,
                generated: $col->generated,
                comparator: $col->comparator,
            );
        }

        return $columns;
    }

    /**
     * @param \ReflectionClass<object> $ref
     * @return list<RelationMetadata>
     */
    private function readRelations(\ReflectionClass $ref): array
    {
        $relations = [];

        foreach ($ref->getProperties() as $prop) {
            $relAttrs = $prop->getAttributes(Relation::class);
            if ($relAttrs === []) {
                continue;
            }

            $rel = $relAttrs[0]->newInstance();
            if (array_diff($rel->cascade, ['persist', 'remove']) !== [] || ($rel->polymorphic && ($rel->morphType ?? '') === '')) {
                throw InvalidRelationOptionException::on(class: $ref->getName(), property: $prop->getName());
            }

            $relations[] = new RelationMetadata(
                propertyName: $prop->getName(),
                type: $rel->type,
                targetEntity: $rel->targetEntity,
                foreignKey: $rel->foreignKey !== '' ? $rel->foreignKey : $this->toSnakeCase($this->classBasename($rel->targetEntity)) . '_id',
                ownerKey: $rel->ownerKey,
                fetch: $rel->fetch instanceof RelationLoadMode
                    ? $rel->fetch
                    : RelationLoadMode::tryFrom($rel->fetch) ?? throw InvalidRelationOptionException::on(class: $ref->getName(), property: $prop->getName()),
                cascade: $rel->cascade,
                pivotTable: $rel->pivotTable,
                pivotForeignKey: $rel->pivotForeignKey,
                pivotRelatedKey: $rel->pivotRelatedKey,
                polymorphic: $rel->polymorphic,
                morphType: $rel->morphType,
                morphClass: $rel->morphClass,
            );
        }

        return $relations;
    }

    /**
     * @param \ReflectionClass<object> $ref
     * @return list<EmbeddedMetadata>
     */
    private function readEmbedded(\ReflectionClass $ref): array
    {
        $embedded = [];

        foreach ($ref->getProperties() as $prop) {
            $embAttrs = $prop->getAttributes(Embedded::class);
            if ($embAttrs === []) {
                continue;
            }

            $emb = $embAttrs[0]->newInstance();

            $embedded[] = new EmbeddedMetadata(
                propertyName: $prop->getName(),
                class: $emb->class,
                prefix: $emb->prefix,
                nullable: $emb->nullable,
            );
        }

        return $embedded;
    }

    /**
     * The columns of an embedded class: one per stored property, typed like a
     * #[Column] without type:, nullable when the object or the property is.
     *
     * @param class-string $class
     * @return list<ColumnMetadata>
     */
    private function embeddedColumns(string $class, string $prefix, bool $nullable): array
    {
        $columns = [];
        foreach ((new \ReflectionClass($class))->getProperties() as $prop) {
            if ($prop->isStatic() || $prop->isVirtual()) {
                continue;
            }
            $columns[] = new ColumnMetadata(
                propertyName: $prop->getName(),
                columnName: $prefix . $prop->getName(),
                type: $this->typeResolver->resolve($prop),
                nullable: $nullable || ($prop->getType()?->allowsNull() ?? true),
                insertable: true,
                updatable: true,
                generated: false,
            );
        }

        return $columns;
    }

    /**
     * @param \ReflectionClass<object> $ref
     * @return array<string, list<string>>
     */
    private function readLifecycleCallbacks(\ReflectionClass $ref): array
    {
        $callbacks = [];

        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach (self::LIFECYCLE_ATTRS as $event => $attrClass) {
                if ($method->getAttributes($attrClass) !== []) {
                    $callbacks[$event][] = $method->getName();
                }
            }
        }

        return $callbacks;
    }

    /**
     * @param \ReflectionClass<object> $ref
     */
    private function readDiscriminator(\ReflectionClass $ref): ?DiscriminatorMetadata
    {
        $attrs = $ref->getAttributes(Discriminator::class);
        if ($attrs === []) {
            return null;
        }

        $disc = $attrs[0]->newInstance();

        return new DiscriminatorMetadata(
            column: $disc->column,
            map: $disc->map,
            rootClass: $ref->getName(),
        );
    }

    private function columnAttrFor(\ReflectionProperty $prop): ?Column
    {
        $attrs = $prop->getAttributes(Column::class);
        return $attrs !== [] ? $attrs[0]->newInstance() : null;
    }

    private function promotedColumn(\ReflectionProperty $property, bool $enabled): ?Column
    {
        if (!$enabled) {
            return null;
        }
        $type = $property->getType();
        if (!$property->isPromoted() || !$property->isPublic() || !$property->isReadOnly() || !$type instanceof \ReflectionNamedType) {
            return null;
        }
        if ($property->getAttributes(Version::class) !== []) {
            return null;
        }
        if (!in_array(needle: $type->getName(), haystack: ['int', 'bool', 'float', 'string', 'array', \DateTimeImmutable::class], strict: true)
            && !is_a(object_or_class: $type->getName(), class: \BackedEnum::class, allow_string: true)) {
            return null;
        }

        return new Column(nullable: $type->allowsNull());
    }

    private function toSnakeCase(string $name): string
    {
        return strtolower((string) preg_replace(pattern: '/[A-Z]/', replacement: '_$0', subject: lcfirst($name)));
    }

    private function classBasename(string $class): string
    {
        $parts = explode('\\', $class);
        return end($parts);
    }
}
