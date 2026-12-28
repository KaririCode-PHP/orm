<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Exception\CompositeKeyNotSupportedException;
use KaririCode\ORM\Exception\InvalidCompositeIdException;
use KaririCode\ORM\Exception\UnknownRelationException;
use KaririCode\ORM\Exception\UnsupportedRelationTypeException;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\ShelfLineFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── CompositeKeyTest ─────────────────────────────────────────────────

/** What a repository does with a key of two columns, and what it refuses (SPEC-001 §5.2, §8.3). */
final class CompositeKeyTest extends TestCase
{
    private Connection $connection;
    private Session $session;

    /** @var AbstractRepository<ShelfLineFixture> */
    private AbstractRepository $lines;

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        $this->connection->execute('CREATE TABLE rp_shelf_lines (shelf_code TEXT NOT NULL, position INTEGER NOT NULL, quantity INTEGER NOT NULL, PRIMARY KEY (shelf_code, position))');
        $this->connection->execute("INSERT INTO rp_shelf_lines VALUES ('north', 1, 10), ('north', 2, 20), ('south', 1, 30)");
        $this->session = SessionFactory::create($this->connection);
        $lines         = $this->session->getRepository(ShelfLineFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $lines);
        $this->lines = $lines;
    }

    #[Test]
    public function theKeyIsGivenByColumnOrByProperty(): void
    {
        $byColumn = $this->lines->find(['shelf_code' => 'north', 'position' => 2]);
        self::assertSame(20, $byColumn?->quantity);
        self::assertSame($byColumn, $this->lines->find(['shelf' => 'north', 'position' => 2]));
        self::assertNull($this->lines->find(['shelf' => 'south', 'position' => 2]));
    }

    #[Test]
    public function aKeyWithoutOneOfItsColumnsIsRefused(): void
    {
        foreach (['north', ['shelf_code' => 'north'], ['shelf' => 'north', 'position' => null]] as $id) {
            try {
                $this->lines->find($id);
                self::fail('An incomplete key was accepted.');
            } catch (InvalidCompositeIdException $refused) {
                self::assertSame(ShelfLineFixture::class, $refused->class);
            }
        }
    }

    #[Test]
    public function anUpdateReachesTheRowOfTheWholeKey(): void
    {
        $this->lines->get(['shelf_code' => 'north', 'position' => 1])->quantity = 11;
        $this->session->flush();

        self::assertSame([11, 20, 30], array_column($this->connection->fetchAll('SELECT quantity FROM rp_shelf_lines ORDER BY shelf_code, position'), 'quantity'));
    }

    #[Test]
    public function aWalkByOneKeyColumnIsRefused(): void
    {
        foreach ([fn(): mixed => $this->lines->paginate(null, 2), fn(): mixed => $this->lines->scan()->current()] as $walk) {
            try {
                $walk();
                self::fail('A composite key was walked by one column.');
            } catch (CompositeKeyNotSupportedException $refused) {
                self::assertSame(ShelfLineFixture::class, $refused->class);
            }
        }
    }

    #[Test]
    public function itsRelationsAreNotLoaded(): void
    {
        $line = $this->lines->get(['shelf_code' => 'north', 'position' => 1]);

        $this->expectException(UnsupportedRelationTypeException::class);
        $this->lines->withRelations([$line], ['memos']);
    }

    #[Test]
    public function aRelationThatDoesNotExistIsNamed(): void
    {
        self::assertSame([], $this->lines->withRelations([], ['nothing']));

        try {
            $this->lines->withRelations([$this->lines->get(['shelf_code' => 'north', 'position' => 1])], ['nothing']);
            self::fail('An unknown relation was accepted.');
        } catch (UnknownRelationException $refused) {
            self::assertSame([ShelfLineFixture::class, 'nothing'], [$refused->class, $refused->name]);
        }
    }
}
