<?php

declare(strict_types=1);

namespace OrmBench\Pg;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;

/**
 * Pre-decoded scalar rows, no database I/O in the timing interval.
 * Doctrine's UnitOfWork manages the materialized entities; the Kariri
 * hydrator and Eloquent newFromBuilder only construct instances here.
 * This is a diagnosis of actual entry-point costs, not a ranking.
 */
final class Micro
{
    public static function mapping(string $engine, int $count): array
    {
        $input = [];
        for ($i = 1; $i <= $count; ++$i) {
            $input[] = ['id' => $i, 'tenant_id' => 1, 'available' => $i % 100];
        }

        $resolve = match ($engine) {
            'kariri' => self::kariri(),
            'doctrine' => self::doctrine(),
            'eloquent' => self::eloquent(),
            default => throw new \InvalidArgumentException('Choose a mapper.'),
        };
        // The first 100 rows warm metadata and code, not the measured identity keys.
        $warm = array_map(static fn(int $i): array => ['id' => $i, 'tenant_id' => 1, 'available' => 0], range(-100, -1));
        array_map($resolve, $warm);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $start = hrtime(true);
        $entities = array_map($resolve, $input);
        $ms = (hrtime(true) - $start) / 1e6;
        $peak = memory_get_peak_usage() - $base;
        foreach ($entities as $i => $entity) {
            $fields = $entity instanceof Stock
                ? [$entity->id, $entity->tenant, $entity->available]
                : [(int) $entity->getKey(), (int) $entity->getAttribute('tenant_id'), (int) $entity->getAttribute('available')];
            Bench::expect($fields === array_values($input[$i]), 'Incorrect hydrated object.');
        }

        return ['ms' => $ms, 'peak_php_bytes' => $peak, 'rows' => count($entities)];
    }

    private static function kariri(): \Closure
    {
        $meta = (new MetadataRegistry(new AttributeReader()))->get(Stock::class);
        $hydrator = new ReadonlyHydrator(new TypeRegistry());

        return static fn(array $row): Stock => $hydrator->hydrate($meta, $row);
    }

    private static function doctrine(): \Closure
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'serverVersion' => '17.12']);
        $config = ORMSetup::createAttributeMetadataConfig([__DIR__], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($db, $config);
        $uow = $em->getUnitOfWork();

        // Pinned Doctrine 3.8.0 diagnostic entry point; does not run a SQL hydrator.
        return static function (array $row) use ($uow): Stock {
            $hints = [];

            return $uow->createEntity(Stock::class, ['id' => $row['id'], 'tenant' => $row['tenant_id'], 'available' => $row['available']], $hints);
        };
    }

    private static function eloquent(): \Closure
    {
        $model = new EloquentStock();

        return static fn(array $row): EloquentStock => $model->newFromBuilder($row, 'bench');
    }
}
