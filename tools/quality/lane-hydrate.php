<?php

declare(strict_types=1);

/*
 * The workload of the lane orm-hydrate, for kcode perf:cachegrind
 * (Specification 4.8.1 §13.4, E-078): every read of an entity turns a row
 * into an object, and every flush turns it back into a row to compare with
 * its snapshot. Devkit passes the number of passes in $argv[1] and counts the
 * instructions of one steady pass. A pass hydrates 1,000 rows of an entity
 * with seven columns (int id, string, decimal, bool, datetime, nullable
 * string, int) through the metadata registry and ReadonlyHydrator, reads
 * every property, and extracts each entity back into a row. A run whose
 * count of rows read back unchanged differs from the expected one fails
 * (ADR-022).
 */

namespace KaririCode\ORM\Tools\Quality;

use KaririCode\ORM\Attribute\Column;
use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Contract\Entity as EntityContract;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// The cycle collector runs when its root buffer fills, at sizes unrelated to the
// hydrator, and would move a count from one run to the next (§13.4).
gc_disable();

const LANE_ROWS = 1_000;

#[Entity(table: 'orders')]
final class LaneOrder implements EntityContract
{
    #[Id]
    #[Column(name: 'id', type: 'int')]
    public readonly int $id;

    #[Column(name: 'customer', type: 'string')]
    public readonly string $customer;

    #[Column(name: 'total', type: 'decimal')]
    public readonly string $total;

    #[Column(name: 'paid', type: 'bool')]
    public readonly bool $paid;

    #[Column(name: 'placed_at', type: 'datetime_immutable')]
    public readonly \DateTimeImmutable $placedAt;

    #[Column(name: 'note', type: 'string', nullable: true)]
    public readonly ?string $note;

    #[Column(name: 'items', type: 'int')]
    public readonly int $items;
}

$metadata = new MetadataRegistry(new AttributeReader());
$hydrator = new ReadonlyHydrator(new TypeRegistry());

$rows = [];
for ($i = 0; $i < LANE_ROWS; ++$i) {
    $rows[] = [
        'id' => $i + 1,
        'customer' => 'customer-' . ($i % 97),
        'total' => sprintf('%d.%02d', 10 + $i % 500, $i % 100),
        'paid' => $i % 3 === 0 ? 1 : 0,
        'placed_at' => sprintf('2026-12-%02d 10:%02d:00', 1 + $i % 28, $i % 60),
        'note' => $i % 5 === 0 ? null : 'leave at the door',
        'items' => 1 + $i % 9,
    ];
}

$passes = (int) ($argv[1] ?? 1);
$unchanged = 0;
for ($pass = 0; $pass < $passes; ++$pass) {
    foreach ($rows as $row) {
        $order = $hydrator->hydrate($metadata->get(LaneOrder::class), $row);
        assert($order instanceof LaneOrder);
        $read = $order->id + strlen($order->customer) + strlen($order->total) + ($order->paid ? 1 : 0)
            + (int) $order->placedAt->format('j') + strlen($order->note ?? '') + $order->items;
        $back = $hydrator->extract($metadata->get(LaneOrder::class), $order);
        $unchanged += $read > 0 && $back['id'] === $row['id'] && $back['customer'] === $row['customer'] ? 1 : 0;
    }
}

if ($unchanged !== $passes * LANE_ROWS) {
    fwrite(STDERR, sprintf("The lane read %d of %d rows back unchanged.\n", $unchanged, $passes * LANE_ROWS));
    exit(1);
}
