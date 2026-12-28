<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Relation;

use KaririCode\ORM\Core\Relation\LazyCollection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── LazyCollectionTest ───────────────────────────────────────────────

/** A lazy to-many relation used as the list it stands for. */
final class LazyCollectionTest extends TestCase
{
    private int $loads = 0;

    /** @var list<ChildEntity> */
    private array $children;

    /** @var LazyCollection<ChildEntity> */
    private LazyCollection $collection;

    protected function setUp(): void
    {
        $this->children   = [new ChildEntity(), new ChildEntity()];
        $this->collection = new LazyCollection(function (): array {
            ++$this->loads;

            return $this->children;
        });
    }

    #[Test]
    public function itIsReadLikeAListAndLoadedOnce(): void
    {
        self::assertFalse($this->collection->isLoaded());

        self::assertSame($this->children, iterator_to_array($this->collection));
        self::assertCount(2, $this->collection);
        self::assertSame($this->children[1], $this->collection[1]);
        self::assertTrue(isset($this->collection[0]));
        self::assertFalse(isset($this->collection[2]));
        self::assertNull($this->collection[2]);
        self::assertSame(1, $this->loads);
    }

    #[Test]
    public function aChangeStartsFromTheLoadedItemsAndKeepsAList(): void
    {
        $added    = new ChildEntity();
        $replaced = new ChildEntity();

        $this->collection[]  = $added;
        $this->collection[0] = $replaced;
        unset($this->collection[1]);

        self::assertSame([$replaced, $added], $this->collection->toList());
        self::assertSame(1, $this->loads);
    }
}
