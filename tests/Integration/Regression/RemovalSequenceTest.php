<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
use KaririCode\ORM\Core\UnitOfWork\IdHistory;
use KaririCode\ORM\Core\UnitOfWork\RelationCascade;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Random\Engine\Mt19937;
use Random\Randomizer;

// ── RemovalSequenceTest ──────────────────────────────────────────────

/**
 * Random sequences in which shelves and volumes are removed, persisted again
 * and moved. What held a removed one goes on holding it. Each flush leaves the
 * rows of those asked for, each volume with the id that its shelf has by then,
 * and the next one writes nothing. SQLite gives the id of the last row again.
 */
#[CoversClass(ForeignKeySync::class)]
#[CoversClass(IdHistory::class)]
#[CoversClass(RelationCascade::class)]
#[CoversClass(UnitOfWork::class)]
final class RemovalSequenceTest extends ForeignKeyTestCase
{
    private const int FLUSHES = 80;

    private Randomizer $random;

    /** @var non-empty-list<ShelfFixture> */
    private array $shelves;

    /** @var list<VolumeFixture> */
    private array $volumes;

    /** @var array<int, true> by spl_object_id, those that have to have a row */
    private array $there = [];

    #[Test]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    public function eachFlushLeavesTheRowsOfThoseAskedFor(int $seed): void
    {
        $this->random  = new Randomizer(new Mt19937($seed));
        $this->shelves = [$this->found(ShelfFixture::class, 1), $this->found(ShelfFixture::class, 2), new ShelfFixture('west')];
        $this->volumes = [...array_values([...$this->shelves[0]->volumes, ...$this->shelves[1]->volumes]), new VolumeFixture('D')];
        foreach ([...$this->shelves, ...$this->volumes] as $entity) {
            $this->session->persist($entity);
            $this->there[spl_object_id($entity)] = true;
        }
        $steps = [];
        for ($flush = 1; $flush <= self::FLUSHES; ++$flush) {
            $steps[] = $this->step();
            $this->flushOnce();
            $message = "seed {$seed}, flush {$flush}, after " . implode('; ', array_slice($steps, -12));
            self::assertSame($this->expectedShelves(), $this->ids('shelves'), $message);
            self::assertSame($this->expectedKeys(), array_column($this->connection->fetchAll('SELECT id, shelf_id FROM volumes ORDER BY id'), 'shelf_id', 'id'), $message);
        }
    }

    /** Removes some, persists some again, or moves one volume. */
    private function step(): string
    {
        $some = array_slice($this->random->shuffleArray([...$this->shelves, ...$this->volumes]), 0, $this->random->getInt(1, 3));

        return match ($this->random->getInt(0, 2)) {
            0       => $this->remove(array_filter($some, $this->isThere(...))),
            1       => $this->persist(array_filter($some, fn(ShelfFixture|VolumeFixture $entity): bool => !$this->isThere($entity))),
            default => $this->move($this->random->shuffleArray($this->volumes)[0], $this->random->shuffleArray([...$this->shelves, null])[0]),
        };
    }

    /** @param array<ShelfFixture|VolumeFixture> $some */
    private function remove(array $some): string
    {
        foreach ($some as $entity) {
            $this->session->remove($entity);
            unset($this->there[spl_object_id($entity)]);
        }

        return 'remove ' . implode(', ', array_map(self::nameOf(...), $some));
    }

    /** @param array<ShelfFixture|VolumeFixture> $some */
    private function persist(array $some): string
    {
        foreach ($some as $entity) {
            $this->session->persist($entity);
            $this->comeBack($entity);
        }

        return 'persist ' . implode(', ', array_map(self::nameOf(...), $some));
    }

    /** All sides change, as an application should do it. A relation that gains one without a row brings it back. */
    private function move(VolumeFixture $volume, ?ShelfFixture $shelf): string
    {
        foreach ($this->shelves as $other) {
            $other->volumes = array_values(array_filter([...$other->volumes], static fn(VolumeFixture $held): bool => $held !== $volume));
        }
        $gained        = $volume->shelf !== $shelf;
        $volume->shelf = $shelf;
        if ($shelf !== null) {
            $shelf->volumes = [...$shelf->volumes, $volume];
        }
        if ($shelf !== null && $gained && ($this->isThere($volume) || $this->isThere($shelf))) {
            $this->comeBack($volume);
            $this->comeBack($shelf);
        }

        return 'move ' . $volume->title . ' to ' . ($shelf === null ? 'none' : $shelf->room);
    }

    /** One without a row is inserted with all that it holds. */
    private function comeBack(ShelfFixture|VolumeFixture $entity): void
    {
        if ($this->isThere($entity)) {
            return;
        }
        $this->there[spl_object_id($entity)] = true;
        foreach ($entity instanceof ShelfFixture ? $entity->volumes : [$entity->shelf] as $held) {
            if ($held !== null) {
                $this->comeBack($held);
            }
        }
    }

    private function isThere(ShelfFixture|VolumeFixture $entity): bool
    {
        return isset($this->there[spl_object_id($entity)]);
    }

    /** @return list<int> */
    private function expectedShelves(): array
    {
        $ids = array_map(static fn(ShelfFixture $shelf): int => $shelf->id, array_values(array_filter($this->shelves, $this->isThere(...))));
        sort($ids);

        return $ids;
    }

    /** @return array<int, int|null> by the id of the volume, that of its shelf; none while that has no row (ON DELETE SET NULL) */
    private function expectedKeys(): array
    {
        $keys = [];
        foreach (array_filter($this->volumes, $this->isThere(...)) as $volume) {
            $keys[$volume->id] = $volume->shelf !== null && $this->isThere($volume->shelf) ? $volume->shelf->id : null;
        }
        ksort($keys);

        return $keys;
    }

    private static function nameOf(ShelfFixture|VolumeFixture $entity): string
    {
        return $entity instanceof ShelfFixture ? $entity->room : $entity->title;
    }
}
