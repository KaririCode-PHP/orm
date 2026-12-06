<?php

declare(strict_types=1);

namespace KaririCode\ORM\Mapping;

use KaririCode\ORM\Exception\MappingException;

// ── MetadataRegistry ─────────────────────────────────────────────────

/**
 * Per-process cache of ClassMetadata: AttributeReader runs at most once per
 * class, every later get() is an array read.
 *
 * get() reads and caches a class on first use; warmUp() does it for a list
 * up front; register() adds metadata built elsewhere; has() answers only
 * for classes already cached (SecondLevelCache relies on that). It also
 * carries the MorphMap of the polymorphic relations.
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
 *     $metadata = new MetadataRegistry(new AttributeReader());
 *     $metadata->warmUp([Order::class, Customer::class]);
 *
 * References: ADR-001; SPEC-001 §3.
 */
final class MetadataRegistry
{
    /** @var array<class-string, ClassMetadata> */
    private array $cache = [];

    public function __construct(
        private readonly AttributeReader $reader,
        /** The aliases polymorphic relations store for entity classes. */
        public readonly MorphMap $morphMap = new MorphMap(),
    ) {}

    /**
     * Returns ClassMetadata for the given entity class.
     *
     * @param class-string $class
     */
    public function get(string $class): ClassMetadata
    {
        return $this->cache[$class] ??= $this->reader->read($class);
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
