<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Hydration;

use KaririCode\ORM\Exception\UnknownTypeException;
use KaririCode\ORM\Core\Hydration\TypeConverter\BoolConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\DateTimeImmutableConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\DecimalConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\EnumConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\FloatConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\IntConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\JsonConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\StringConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\TypeConverter;
use KaririCode\ORM\Core\Hydration\TypeConverter\UuidConverter;

// ── TypeRegistry ─────────────────────────────────────────────────────

/**
 * Map from type keys (#[Column(type: …)], or inferred) to TypeConverter
 * instances; the keys are mapping vocabulary, not SQL types.
 *
 * The defaults cover string, text, varchar, char; int, integer, bigint,
 * smallint; float, double; decimal, numeric, money; bool, boolean; uuid;
 * datetime, datetime_immutable, datetimetz, timestamp, timestamptz; json,
 * jsonb, array. Enum classes get an EnumConverter keyed by class name,
 * registered by ReadonlyHydrator on first use. get() of an unknown key
 * throws UnknownTypeException.
 *
 * Preconditions: register custom converters at boot; register() replaces
 * an existing key.
 *
 * Thread-safety: mutable map shared by the hydrator; write to it at boot and
 * treat it as read-only afterwards (enum registration is idempotent).
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Hydration\TypeConverter\IntConverter;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 *
 * $types = new TypeRegistry();
 * assert($types->get('jsonb')->toDb(['a' => 1]) === '{"a":1}');
 *
 * $types->register('money', new IntConverter());   // replaces the decimal converter
 *
 * assert($types->has('money') && $types->get('money')->toPHP('1999') === 1999);
 * ```
 *
 * References: ADR-005; SPEC-001 §14.
 *
 * @api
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
            throw UnknownTypeException::named($typeName);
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
        $this->converters['uuid_strict'] = new UuidConverter(strict: true);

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
