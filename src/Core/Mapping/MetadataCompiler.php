<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Mapping;

/**
 * Exports warmed mappings as PHP constructor expressions for OPcache.
 *
 * Preconditions: compile trusted application metadata during the build.
 * Thread-safety: no shared state.
 * Side effects: returns source text for an immutable deployment artifact.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataCompiler;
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
 * $file = sys_get_temp_dir() . '/orm-mapping-' . getmypid() . '.php';
 * file_put_contents($file, (new MetadataCompiler())->compile($registry));   // at build time
 *
 * $compiled = MetadataRegistry::compiled(require $file);                    // at run time
 * unlink($file);
 *
 * assert($compiled->get(Order::class)->table === 'orders');
 * ```
 *
 * References: ADR-001, SPEC-001 §3.
 *
 * @api
 */
final readonly class MetadataCompiler
{
    public function compile(MetadataRegistry $registry): string
    {
        $entries = $registry->all();
        ksort($entries);
        $code = "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n";
        foreach ($entries as $metadata) {
            $code .= '    ' . $this->literal($metadata) . ",\n";
        }

        return $code . "];\n";
    }

    private function literal(mixed $value): string
    {
        if ($value instanceof \UnitEnum) {
            return '\\' . $value::class . '::' . $value->name;
        }
        if (is_object($value)) {
            $arguments = [];
            $properties = get_object_vars($value);
            foreach (array_keys($properties) as $key) {
                $arguments[] = $key . ': ' . $this->literal($properties[$key]);
            }

            return 'new \\' . $value::class . '(' . implode(', ', $arguments) . ')';
        }
        if (is_array($value)) {
            $items = [];
            foreach (array_keys($value) as $key) {
                $items[] = var_export($key, true) . ' => ' . $this->literal($value[$key]);
            }

            return '[' . implode(', ', $items) . ']';
        }

        return var_export($value, true);
    }
}
