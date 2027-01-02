<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

// ── DeletedBeforeItsParentTest ───────────────────────────────────────

/**
 * A child that is deleted already as its parent is removed: the cascade wrote
 * the moment of its soft delete again and ran its callbacks a second time
 * (ADR-010, SPEC-001 §8.5).
 */
#[CoversClass(UnitOfWork::class)]
final class DeletedBeforeItsParentTest extends ForeignKeyTestCase
{
    private const string LONG_AGO = '2020-01-31 08:00:00.000000';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'CREATE TABLE folders (id INTEGER PRIMARY KEY, parent_id INTEGER NULL, name TEXT NOT NULL, deleted_at TEXT NULL)',
            'CREATE TABLE documents (id INTEGER PRIMARY KEY, folder_id INTEGER NULL REFERENCES folders (id), title TEXT NOT NULL, version INTEGER NOT NULL, deleted_at TEXT NULL)',
            'CREATE TABLE slips (id INTEGER PRIMARY KEY, folder_id INTEGER NULL, title TEXT NOT NULL)',
            "INSERT INTO folders VALUES (1, NULL, 'north', NULL)",
            "INSERT INTO documents VALUES (10, 1, 'A', 3, '" . self::LONG_AGO . "'), (20, 1, 'B', 0, NULL)",
            "INSERT INTO slips VALUES (1, 1, 'S')",
        ] as $sql) {
            $this->connection->execute($sql);
        }
    }

    /**
     * The binder names its documents in #[SoftDeletable], the folder in the cascade of the relation.
     *
     * @param class-string<BinderFixture|FolderFixture> $class
     */
    #[Test]
    #[TestWith([BinderFixture::class], 'by the cascade of the soft delete')]
    #[TestWith([FolderFixture::class], 'by the cascade of remove()')]
    public function itKeepsTheMomentOfItsSoftDelete(string $class): void
    {
        $this->session->remove($this->found($class, 1));
        $this->flushOnce();

        self::assertSame([self::LONG_AGO, 3], [$this->row('documents', 10)['deleted_at'], $this->row('documents', 10)['version']]);
        self::assertNotNull($this->row('documents', 20)['deleted_at']);
    }

    /** @param class-string<BinderFixture|FolderFixture> $class */
    #[Test]
    #[TestWith([BinderFixture::class], 'by the cascade of the soft delete')]
    #[TestWith([FolderFixture::class], 'by the cascade of remove()')]
    public function soDoesOneThatTheSameSessionDeleted(string $class): void
    {
        $parent   = $this->found($class, 1);
        $document = $this->documentIn($parent, 20);
        $this->session->remove($document);
        $this->flushOnce();
        $row = $this->row('documents', 20);
        $this->session->remove($parent);
        $this->flushOnce();

        self::assertSame($row, $this->row('documents', 20));
    }

    /** @param class-string<BinderFixture|FolderFixture> $class */
    #[Test]
    #[TestWith([BinderFixture::class], 'by the cascade of the soft delete')]
    #[TestWith([FolderFixture::class], 'by the cascade of remove()')]
    public function oneWhoseMarkWasTakenOffByHandIsDeletedWithIt(string $class): void
    {
        $parent = $this->found($class, 1);
        $this->documentIn($parent, 10)->deletedAt = null;
        $this->session->flush();
        $this->session->remove($parent);
        $this->flushOnce();

        self::assertNotContains($this->row('documents', 10)['deleted_at'], [null, self::LONG_AGO]);
    }

    /** The last call decides, so the document is deleted after all. */
    #[Test]
    public function aRestoreThatIsNotFlushedIsTakenBack(): void
    {
        $folder = $this->found(FolderFixture::class, 1);
        $this->session->restore($this->documentIn($folder, 10));
        $this->session->remove($folder);
        $this->flushOnce();

        self::assertNotNull($this->row('documents', 10)['deleted_at']);
    }

    /** Its row is there still. */
    #[Test]
    public function forceDeleteOfTheParentDeletesItsRow(): void
    {
        $this->session->forceDelete($this->found(FolderFixture::class, 1));
        $this->flushOnce();

        self::assertSame([[], []], [$this->ids('folders'), $this->ids('documents')]);
    }

    // ── Callbacks ────────────────────────────────────────────────────────

    /** @param class-string<SheetFixture|SlipFixture> $class */
    #[Test]
    #[TestWith([SheetFixture::class, 20], 'of a soft delete')]
    #[TestWith([SlipFixture::class, 1], 'of a DELETE')]
    public function itsCallbacksRunOnce(string $class, int $id): void
    {
        $tray  = $this->found(TrayFixture::class, 1);
        $child = $this->found($class, $id);
        self::assertContains($child, [...$tray->sheets, ...$tray->slips]);
        $this->session->remove($child);
        $this->session->flush();
        $this->session->remove($tray);
        $this->session->flush();

        self::assertSame(['preRemove', 'postRemove'], $child->calls);
    }

    private function documentIn(Entity $parent, int $id): DocumentFixture
    {
        self::assertTrue($parent instanceof BinderFixture || $parent instanceof FolderFixture);
        foreach ($parent->documents as $document) {
            if ($document->id === $id) {
                return $document;
            }
        }
        self::fail("no document {$id}");
    }
}
