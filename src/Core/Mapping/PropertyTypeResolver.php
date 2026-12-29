<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Mapping;

// ── PropertyTypeResolver ─────────────────────────────────────────────

/**
 * Infers the TypeRegistry key of a property from its declared PHP type,
 * when #[Column] or #[Id] omit type: and for embedded properties.
 *
 * int, float and bool map to themselves, array to json, a DateTimeInterface
 * to datetime_immutable, an enum to its class name, and everything else
 * (untyped, union and intersection types, other classes) to string — the
 * typed-property defaults of Doctrine ORM 2.9+.
 *
 * Preconditions: a DateTime (mutable) property maps to datetime_immutable,
 * whose converter returns DateTimeImmutable.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Mapping\PropertyTypeResolver;
 *
 * $order = new class {
 *     public DateTimeImmutable $placedAt;
 *     public array $tags;
 * };
 * $resolver = new PropertyTypeResolver();
 *
 * assert($resolver->resolve(new ReflectionProperty($order, 'placedAt')) === 'datetime_immutable');
 * assert($resolver->resolve(new ReflectionProperty($order, 'tags')) === 'json');
 * ```
 *
 * References: SPEC-001 §3.1, §14.
 *
 * @api
 */
final readonly class PropertyTypeResolver
{
    public function resolve(\ReflectionProperty $property): string
    {
        $type = $property->getType();

        if (!$type instanceof \ReflectionNamedType) {
            return 'string';
        }

        $name = $type->getName();

        if ($type->isBuiltin()) {
            return match ($name) {
                'int'   => 'int',
                'float' => 'float',
                'bool'  => 'bool',
                'array' => 'json',
                default => 'string',
            };
        }

        return match (true) {
            is_a(object_or_class: $name, class: \DateTimeInterface::class, allow_string: true) => 'datetime_immutable',
            enum_exists($name)                           => $name,
            default                                      => 'string',
        };
    }
}
