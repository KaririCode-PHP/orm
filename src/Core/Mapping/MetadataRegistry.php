<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Mapping;

use KaririCode\ORM\Exception\UnknownDiscriminatorValueException;
use KaririCode\ORM\Exception\MappingException;

// ── MetadataRegistry ─────────────────────────────────────────────────

/**
 * Per-process cache of ClassMetadata: AttributeReader runs at most once per
 * class, every later get() is an array read.
 *
 * get() reads and caches a class on first use, a single-table subclass
 * with its root; warmUp() does it for a list up front; register() adds
 * metadata built elsewhere; has() answers only for classes already cached
 * (SecondLevelCache relies on that). forRow() picks the class a row of a
 * single-table hierarchy is hydrated as. It also carries the MorphMap of
 * the polymorphic relations.
 *
 * Preconditions: classes are entities; get() of an unmapped class throws
 * MappingException.
 *
 * Thread-safety: get() fills the cache lazily; in Swoole or RoadRunner call
 * warmUp() at boot so workers only read it afterwards.
 *
 * Side effects: none beyond the cache.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $registry = new MetadataRegistry(new AttributeReader());
 * $registry->warmUp([Order::class]);
 *
 * assert($registry->has(Order::class));
 * assert($registry->get(Order::class) === $registry->get(Order::class));   // read once
 * ```
 *
 * References: ADR-001, ADR-018; SPEC-001 §3, §3.4.
 *
 * @api
 */
final class MetadataRegistry
{
    /** @var array<class-string, ClassMetadata> */
    private array $cache = [];

    public function __construct(
        private readonly ?AttributeReader $reader,
        /** The aliases polymorphic relations store for entity classes. */
        public readonly MorphMap $morphMap = new MorphMap(),
    ) {}

    /** @param iterable<ClassMetadata> $entries */
    public static function compiled(iterable $entries, MorphMap $morphMap = new MorphMap()): self
    {
        $registry = new self(null, $morphMap);
        foreach ($entries as $entry) {
            $registry->register($entry);
        }

        return $registry;
    }

    /**
     * Returns ClassMetadata for the given entity class; a single-table
     * subclass's root is read with it, since its rows are tracked and cached
     * under the root (has() then answers for the root too).
     *
     * @param class-string $class
     */
    public function get(string $class): ClassMetadata
    {
        if (isset($this->cache[$class])) {
            return $this->cache[$class];
        }

        if ($this->reader === null) {
            throw \KaririCode\ORM\Exception\MissingCompiledMappingException::onLookup();
        }
        $meta = $this->cache[$class] = $this->reader->read($class);
        if ($meta->inheritanceRoot !== null) {
            $this->get($meta->inheritanceRoot);
        }

        return $meta;
    }

    /**
     * The metadata a row is hydrated with: for a single-table hierarchy, the
     * class its discriminator value names; $meta otherwise.
     *
     * @param array<string, mixed> $row
     * @throws UnknownDiscriminatorValueException when the value is not in the map
     */
    public function forRow(ClassMetadata $meta, array $row): ClassMetadata
    {
        $discriminator = $meta->discriminator;
        if ($discriminator === null) {
            return $meta;
        }

        $class = self::classFor(discriminator: $discriminator, value: $row[$discriminator->column] ?? null);

        return $class !== null ? $this->get($class) : throw UnknownDiscriminatorValueException::inColumn(class: $discriminator->rootClass, column: $discriminator->column);
    }

    /** @return class-string|null */
    private static function classFor(DiscriminatorMetadata $discriminator, mixed $value): ?string
    {
        return is_scalar($value) ? $discriminator->resolveClass((string) $value) : null;
    }

    /**
     * Warm-up: pre-reads metadata for all given entity classes.
     *
     * Call during application boot to front-load Reflection cost.
     *
     * @param list<class-string> $classes
     */
    public function warmUp(array $classes): void
    {
        foreach ($classes as $class) {
            $this->get($class);
        }
    }

    /**
     * Registers pre-built metadata for a class, bypassing attribute reading.
     *
     * Supports programmatic mapping and test fixtures (anonymous classes,
     * hand-built ClassMetadata). Equivalent to Doctrine's
     * ClassMetadataFactory::setMetadataFor(). A later register() for the same
     * class replaces the previous entry.
     */
    public function register(ClassMetadata $metadata): void
    {
        $this->cache[$metadata->class] = $metadata;
    }

    /**
     * Returns true if metadata for the class is already cached.
     *
     * @param string $class any class name; only metadata already read is found
     */
    public function has(string $class): bool
    {
        return isset($this->cache[$class]);
    }

    /**
     * Returns all cached metadata (for schema/migration tools).
     *
     * @return array<class-string, ClassMetadata>
     */
    public function all(): array
    {
        return $this->cache;
    }

    /**
     * Returns FQCN of all currently registered entity classes.
     * Used by SchemaComparator::diff() when no specific classes are provided.
     *
     * @return list<class-string>
     */
    public function registeredClasses(): array
    {
        return array_keys($this->cache);
    }
}
