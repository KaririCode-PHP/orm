<?php

declare(strict_types=1);

namespace KaririCode\ORM\Mapping;

use KaririCode\ORM\Exception\MappingException;

// ── MetadataRegistry ─────────────────────────────────────────────────

/**
 * Process-scoped cache of ClassMetadata instances.
 *
 * AttributeReader is called at most once per entity class per process.
 * Subsequent lookups are O(1) array reads — no Reflection overhead on hot path.
 *
 * Thread safety: PHP shares nothing between requests in FPM. In Swoole/RoadRunner
 * the registry is populated during warmup and shared as read-only state — safe
 * because ClassMetadata is fully immutable after construction.
 */
final class MetadataRegistry
{
    /** @var array<class-string, ClassMetadata> */
    private array $cache = [];

    public function __construct(private readonly AttributeReader $reader) {}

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
