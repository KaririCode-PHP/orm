<?php

declare(strict_types=1);

namespace KaririCode\ORM\Mapping;

// ── PropertyTypeResolver ─────────────────────────────────────────────

/**
 * Infers a TypeRegistry key from a property's declared PHP type.
 *
 * Used when #[Column] omits `type:` and for embedded value-object properties,
 * following the typed-property default mapping popularised by Doctrine ORM 2.9+:
 * int → int, float → float, bool → bool, array → json,
 * DateTimeInterface → datetime_immutable, enum → its FQCN (EnumConverter),
 * anything else → string.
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
            is_a($name, \DateTimeInterface::class, true) => 'datetime_immutable',
            enum_exists($name)                           => $name,
            default                                      => 'string',
        };
    }
}
