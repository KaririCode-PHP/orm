<?php

declare(strict_types=1);

namespace KaririCode\ORM\Hydration;

use KaririCode\ORM\Exception\HydrationException;
use KaririCode\ORM\Hydration\TypeConverter\BoolConverter;
use KaririCode\ORM\Hydration\TypeConverter\DateTimeImmutableConverter;
use KaririCode\ORM\Hydration\TypeConverter\DecimalConverter;
use KaririCode\ORM\Hydration\TypeConverter\EnumConverter;
use KaririCode\ORM\Hydration\TypeConverter\FloatConverter;
use KaririCode\ORM\Hydration\TypeConverter\IntConverter;
use KaririCode\ORM\Hydration\TypeConverter\JsonConverter;
use KaririCode\ORM\Hydration\TypeConverter\StringConverter;
use KaririCode\ORM\Hydration\TypeConverter\TypeConverter;
use KaririCode\ORM\Hydration\TypeConverter\UuidConverter;

// ── TypeRegistry ─────────────────────────────────────────────────────

/**
 * Registry mapping type names to TypeConverter instances.
 *
 * Type names are the values used in #[Column(type: '...')] — not SQL types.
 * The mapping isolates SQL dialect details from entity metadata.
 *
 * Default registrations match the most common PostgreSQL column types.
 * Custom converters can be added via register() at boot time.
 *
 * Enum converters are keyed by the PHP FQCN of the enum class and registered
 * dynamically on first encounter by the ReadonlyHydrator.
 */
final class TypeRegistry
{
    /** @var array<string, TypeConverter> */
    private array $converters = [];

    public function __construct()
    {
        $this->registerDefaults();
    }

    public function register(string $typeName, TypeConverter $converter): void
    {
        $this->converters[$typeName] = $converter;
    }

    public function get(string $typeName): TypeConverter
    {
        if (!isset($this->converters[$typeName])) {
            throw HydrationException::unknownType($typeName);
        }
        return $this->converters[$typeName];
    }

    public function has(string $typeName): bool
    {
        return isset($this->converters[$typeName]);
    }

    /**
     * Registers an enum converter keyed by the enum's FQCN.
     *
     * Called lazily by the ReadonlyHydrator when it encounters a property
     * whose type resolves to an enum class.
     *
     * @param class-string<\UnitEnum> $enumClass
     */
    public function registerEnum(string $enumClass): void
    {
        if (!isset($this->converters[$enumClass])) {
            $this->converters[$enumClass] = new EnumConverter($enumClass);
        }
    }

    // ── Private ──────────────────────────────────────────────────────────

    private function registerDefaults(): void
    {
        $string   = new StringConverter();
        $int      = new IntConverter();
        $float    = new FloatConverter();
        $bool     = new BoolConverter();
        $uuid     = new UuidConverter();
        $datetime = new DateTimeImmutableConverter();
        $json     = new JsonConverter();
        $decimal  = new DecimalConverter();

        // string family
        $this->converters['string']  = $string;
        $this->converters['text']    = $string;
        $this->converters['varchar'] = $string;
        $this->converters['char']    = $string;

        // numeric family
        $this->converters['int']     = $int;
        $this->converters['integer'] = $int;
        $this->converters['bigint']  = $int;
        $this->converters['smallint'] = $int;
        $this->converters['float']   = $float;
        $this->converters['double']  = $float;
        $this->converters['decimal'] = $decimal;
        $this->converters['numeric'] = $decimal;
        $this->converters['money']   = $decimal;

        // boolean
        $this->converters['bool']    = $bool;
        $this->converters['boolean'] = $bool;

        // uuid
        $this->converters['uuid'] = $uuid;

        // datetime family
        $this->converters['datetime']           = $datetime;
        $this->converters['datetime_immutable'] = $datetime;
        $this->converters['datetimetz']         = $datetime;
        $this->converters['timestamp']          = $datetime;
        $this->converters['timestamptz']        = $datetime;

        // json family
        $this->converters['json']  = $json;
        $this->converters['jsonb'] = $json;
        $this->converters['array'] = $json;
    }
}
