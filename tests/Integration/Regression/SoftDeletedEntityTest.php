<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Core\UnitOfWork\EntityState;
use KaririCode\ORM\Core\UnitOfWork\IdHistory;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

// ── SoftDeletedEntityTest ────────────────────────────────────────────

/**
 * After its soft delete was flushed an entity has its row still. The session
 * took it for one without a row: persist() inserted a second one, deleted from
 * its birth, and restore() lost what had changed (SPEC-001 §4.4, §8.5).
 */
#[CoversClass(UnitOfWork::class)]
#[CoversClass(IdHistory::class)]
final class SoftDeletedEntityTest extends ForeignKeyTestCase
{
    private DocumentFixture $document;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'CREATE TABLE folders (id INTEGER PRIMARY KEY, parent_id INTEGER NULL REFERENCES folders (id), name TEXT NOT NULL, deleted_at TEXT NULL)',
            'CREATE TABLE documents (id INTEGER PRIMARY KEY, folder_id INTEGER NULL REFERENCES folders (id), title TEXT NOT NULL, version INTEGER NOT NULL, deleted_at TEXT NULL)',
            "INSERT INTO folders VALUES (1, NULL, 'north', NULL), (2, NULL, 'south', NULL), (3, 2, 'attic', NULL)",
            "INSERT INTO documents VALUES (10, 1, 'A', 3, NULL), (20, 1, 'B', 0, NULL)",
        ] as $sql) {
            $this->connection->execute($sql);
        }
        $this->document = $this->found(DocumentFixture::class, 10);
    }

    // ── Persisted or saved ───────────────────────────────────────────────

    /** @param 'persist'|'save' $call */
    #[Test]
    #[TestWith(['persist', false], 'persist()')]
    #[TestWith(['persist', true], 'persist() after a find()')]
    #[TestWith(['save', false], 'save()')]
    #[TestWith(['save', true], 'save() after a find()')]
    public function itsChangesGoToItsOwnRowAndItStaysDeleted(string $call, bool $looked): void
    {
        $this->softDelete($this->document);
        if ($looked) {
            self::assertNull($this->session->getRepository(DocumentFixture::class)->find(10));
        }
        $this->document->title = 'A, annotated';
        $call === 'save' ? $this->session->getRepository(DocumentFixture::class)->save($this->document) : $this->session->persist($this->document);
        self::assertSame(EntityState::Managed, $this->session->stateOf($this->document));
        $this->flushOnce();

        self::assertSame([[10, 1, 'A, annotated', 5, 'deleted'], [20, 1, 'B', 0, 'there']], $this->documents());
    }

    #[Test]
    public function withoutAChangeNothingIsWritten(): void
    {
        $this->softDelete($this->document);
        $this->session->persist($this->document);
        $this->session->flush();

        self::assertSame([], $this->writes());
    }

    /** It was inserted over its own row, which its id of two columns did not tell. */
    #[Test]
    public function anIdOfTwoColumnsIsNoReasonToInsertIt(): void
    {
        [$slot] = [...$this->found(ShelfFixture::class, 1)->slots];
        $this->softDelete($slot);
        $this->session->persist($slot);
        $this->session->flush();

        self::assertSame([], $this->writes());
    }

    /** The mark is a property like any other, so what the application writes there counts. */
    #[Test]
    public function theMarkMayBeTakenOffByHand(): void
    {
        $this->softDelete($this->document);
        $this->document->deletedAt = null;
        $this->session->persist($this->document);
        $this->flushOnce();

        self::assertSame([[10, 1, 'A', 5, 'there'], [20, 1, 'B', 0, 'there']], $this->documents());
        self::assertSame($this->document, $this->session->getRepository(DocumentFixture::class)->find(10));
    }

    // ── Restored ─────────────────────────────────────────────────────────

    /** The change was neither written nor seen by any later flush. */
    #[Test]
    #[TestWith([false], 'at once')]
    #[TestWith([true], 'after a find()')]
    public function restoreWritesWhatChangedMeanwhile(bool $looked): void
    {
        $this->softDelete($this->document);
        $this->document->title = 'A, corrected';
        if ($looked) {
            self::assertNull($this->session->getRepository(DocumentFixture::class)->find(10));
        }
        $this->session->restore($this->document);
        $this->flushOnce();

        self::assertSame([[10, 1, 'A, corrected', 6, 'there'], [20, 1, 'B', 0, 'there']], $this->documents());
        self::assertSame($this->document, $this->session->getRepository(DocumentFixture::class)->find(10), 'one row, one object');
    }

    /** They were inserted by the second flush. */
    #[Test]
    public function restoreInsertsTheChildrenThatItGainedMeanwhile(): void
    {
        $folder = $this->found(FolderFixture::class, 2);
        $this->softDelete($folder);
        $folder->documents = [new DocumentFixture('C')];
        $this->session->restore($folder);
        $this->flushOnce();

        self::assertSame([21, 2, 'C', 0, 'there'], $this->documents()[2]);
    }

    /** One that is new and was not removed with it is as new as it was; one that was deleted for good before stays so. */
    #[Test]
    public function ofTheFoldersInItRestoreInsertsTheNewOne(): void
    {
        $folder = $this->found(FolderFixture::class, 2);
        $attic = $this->found(FolderFixture::class, 3);
        self::assertSame([$attic], [...$folder->folders]);
        $this->session->forceDelete($attic);
        $this->flushOnce();
        $folder->folders = [$attic, new FolderFixture('cellar')];
        $this->session->remove($folder);
        $this->session->flush();
        self::assertSame([1, 2], $this->ids('folders'));
        $this->session->restore($folder);
        $this->flushOnce();

        self::assertSame([[1, 'north', null], [2, 'south', null], [3, 'cellar', 2]], array_map(
            static fn(array $row): array => [$row['id'], $row['name'], $row['parent_id']],
            $this->connection->fetchAll('SELECT * FROM folders ORDER BY id'),
        ));
    }

    /** remove() of the folder reached it, so it is deleted like the documents with a row, which restore() leaves deleted too. */
    #[Test]
    public function restoreInsertsNoDocumentThatWasRemovedWithTheFolder(): void
    {
        $folder = $this->found(FolderFixture::class, 2);
        $folder->documents = [new DocumentFixture('C')];
        $this->softDelete($folder);
        $this->session->restore($folder);
        $this->flushOnce();

        self::assertSame([10, 20], $this->ids('documents'));
    }

    // ── Gained by a relation ─────────────────────────────────────────────

    /** The move was lost, or after a find() a second row was inserted. */
    #[Test]
    #[TestWith([false], 'at once')]
    #[TestWith([true], 'after a find()')]
    public function aCollectionThatGainsItGivesItsKeyToItsRow(bool $looked): void
    {
        $this->softDelete($this->document);
        if ($looked) {
            self::assertNull($this->session->getRepository(DocumentFixture::class)->find(10));
        }
        $this->found(FolderFixture::class, 2)->documents = [$this->document];
        $this->flushOnce();

        self::assertSame([[10, 2, 'A', 5, 'deleted'], [20, 1, 'B', 0, 'there']], $this->documents());
    }

    // ── Read again ───────────────────────────────────────────────────────

    /**
     * The session gave the same object, detached, so a change to it was lost in silence.
     *
     * @param 'find'|'findAll'|'collection' $read
     */
    #[Test]
    #[TestWith(['find'], 'by find()')]
    #[TestWith(['findAll'], 'by findAll()')]
    #[TestWith(['collection'], 'by a collection')]
    public function oneThatIsReadAgainIsManagedAgain(string $read): void
    {
        $this->softDelete($this->document);
        $given = match ($read) {
            'find'       => $this->withTrashed()->find(10),
            'findAll'    => $this->withTrashed()->findAll()[0],
            'collection' => [...$this->found(FolderFixture::class, 1)->documents][0],
        };
        self::assertSame([$this->document, EntityState::Managed], [$given, $this->session->stateOf($this->document)]);
        $this->document->title = 'A, annotated';
        $this->flushOnce();

        self::assertSame([10, 1, 'A, annotated', 5, 'deleted'], $this->documents()[0]);
    }

    #[Test]
    public function soIsOneThatAReferenceGives(): void
    {
        $folder = $this->found(FolderFixture::class, 1);
        $this->softDelete($folder);
        $this->connection->execute("INSERT INTO documents VALUES (30, 1, 'C', 0, NULL)");
        self::assertSame($folder, $this->found(DocumentFixture::class, 30)->folder);
        $folder->name = 'north, closed';
        $this->flushOnce();

        self::assertSame('north, closed', $this->row('folders', 1)['name']);
    }

    /** That it was read is no change, and takes no removal back. */
    #[Test]
    #[TestWith([false], 'after the flush')]
    #[TestWith([true], 'before it')]
    public function aReadAloneWritesNothing(bool $pending): void
    {
        $this->session->remove($this->document);
        if (!$pending) {
            $this->session->flush();
        }
        self::assertSame($this->document, $this->withTrashed()->find(10));
        self::assertSame($pending ? EntityState::Removed : EntityState::Managed, $this->session->stateOf($this->document));
        $this->session->flush();

        self::assertSame([[10, 1, 'A', 4, 'deleted'], [20, 1, 'B', 0, 'there']], $this->documents());
    }

    // ── Removed again ────────────────────────────────────────────────────

    /** It was scheduled for an INSERT and for an UPDATE. */
    #[Test]
    public function aSecondRemovalThatIsTakenBackLeavesItAsItWas(): void
    {
        $this->softDelete($this->document);
        $this->session->remove($this->document);
        $this->session->persist($this->document);
        $this->session->flush();

        self::assertSame([], $this->writes());
        self::assertSame([10, 1, 'A', 4, 'deleted'], $this->documents()[0]);
    }

    #[Test]
    public function itMayBeMarkedOnceMoreAndRestoredAfterThat(): void
    {
        $this->softDelete($this->document);
        $this->document->title = 'A, corrected';
        $this->softDelete($this->document);
        $this->session->restore($this->document);
        $this->flushOnce();

        self::assertSame([10, 1, 'A, corrected', 7, 'there'], $this->documents()[0]);
    }

    #[Test]
    public function itMayBeDeletedForGood(): void
    {
        $this->softDelete($this->document);
        $this->session->forceDelete($this->document);
        $this->flushOnce();

        self::assertSame([[20, 1, 'B', 0, 'there']], $this->documents());
    }

    /** Its row was not known any more, so a removal of the folder that it had left took it along. */
    #[Test]
    public function theFolderThatItHadLeftDoesNotMarkItAgain(): void
    {
        $folder = $this->found(FolderFixture::class, 1);
        self::assertContains($this->document, [...$folder->documents]);
        $this->document->folderId = 2;
        $this->softDelete($this->document);
        $this->session->persist($this->document);
        $this->flushOnce();
        $this->softDelete($this->document);
        $moment = $this->document->deletedAt;
        $this->softDelete($folder);

        self::assertSame($moment, $this->document->deletedAt);
        self::assertSame([[10, 2, 'A', 6, 'deleted'], [20, 1, 'B', 1, 'deleted']], $this->documents());
    }

    // ── A row that this session never read ───────────────────────────────

    /** What the object holds may be older than the row, so restore() writes nothing but the mark. */
    #[Test]
    public function oneThatWasNeverReadIsOnlyRestored(): void
    {
        $this->session = SessionFactory::create($this->connection);
        $this->softDelete($this->document);
        $this->document->title = 'of another session';
        $this->session->restore($this->document);
        $this->flushOnce();
        self::assertSame([10, 1, 'A', 5, 'there'], $this->documents()[0]);

        $this->session->persist($this->document);
        $this->session->flush();
        self::assertSame([], $this->writes(), 'it is an entity like any other now');
    }

    #[Test]
    public function oneThatWasNeverReadIsWrittenWholeWhenItIsPersisted(): void
    {
        $this->session = SessionFactory::create($this->connection);
        $this->softDelete($this->document);
        $this->document->title = 'A, annotated';
        $this->session->persist($this->document);
        $this->flushOnce();

        self::assertSame([[10, 1, 'A, annotated', 5, 'deleted'], [20, 1, 'B', 0, 'there']], $this->documents());
    }

    // ── Another row ──────────────────────────────────────────────────────

    /** The object had the mark of its removal still, and the new row was inserted with it. */
    #[Test]
    #[TestWith([false, false], 'after its removal from the trash')]
    #[TestWith([false, true], 'after that, and a removal that is taken back')]
    #[TestWith([true, false], 'after a removal before its first flush')]
    #[TestWith([true, true], 'after such a one, and a removal that is taken back')]
    public function aNewRowIsNotDeleted(bool $new, bool $again): void
    {
        $document = $new ? new DocumentFixture('C') : $this->document;
        if ($new) {
            $this->session->persist($document);
        } else {
            $this->softDelete($document);
            $this->session->forceDelete($document);
            $this->flushOnce();
        }
        $this->softDelete($document);
        self::assertNotNull($document->deletedAt, 'the object says what was asked for');
        if ($again) {
            $this->session->remove($document);
        }
        $this->session->persist($document);
        $this->flushOnce();

        self::assertContains([21, $new ? null : 1, $new ? 'C' : 'A', 0, 'there'], $this->documents());
    }

    /** As when a history is imported. */
    #[Test]
    public function oneThatIsNewMayBeInsertedAsDeleted(): void
    {
        $document = new DocumentFixture('C');
        $document->deletedAt = new \DateTimeImmutable('2020-01-01 UTC');
        $this->session->persist($document);
        $this->session->remove($document);
        $this->session->persist($document);
        $this->flushOnce();

        self::assertSame([21, null, 'C', 0, 'deleted'], $this->documents()[2]);
    }

    // ── What it holds as it is deleted ───────────────────────────────────

    /** Its row stays, so its key is as good as before. The folder in it got none, or stayed where it was. */
    #[Test]
    #[TestWith(['new, persisted with it'])]
    #[TestWith(['new, persisted by itself'])]
    #[TestWith(['with a row'])]
    public function itGivesItsKeyToTheFolderInIt(string $inner): void
    {
        $folder = $this->found(FolderFixture::class, 1);
        $within = $inner === 'with a row' ? $this->found(FolderFixture::class, 3) : new FolderFixture('cellar');
        $folder->folders = [$within];
        $this->session->persist($inner === 'new, persisted by itself' ? $within : $folder);
        $this->softDelete($folder);

        $row = $this->row('folders', $within->id);
        self::assertSame([1, null, 1], [$row['parent_id'], $row['deleted_at'], $within->parentId]);
    }

    #[Test]
    #[TestWith([1, 2])]
    #[TestWith([2, 1])]
    public function aFolderThatStaysComesBeforeIt(int $stays, int $goes): void
    {
        $cellar = new FolderFixture('cellar');
        $this->found(FolderFixture::class, 1)->folders = [$cellar];
        $this->found(FolderFixture::class, 2)->folders = [$cellar];
        $this->session->persist($cellar);
        $this->softDelete($this->found(FolderFixture::class, $goes));

        self::assertSame($stays, $this->row('folders', $cellar->id)['parent_id']);
    }

    /** It waits for its row still when the other folder is deleted, and took the document along. */
    #[Test]
    #[TestWith([false], 'remove()')]
    #[TestWith([true], 'forceDelete()')]
    public function aDocumentThatGoesToAFolderPersistedAgainIsKept(bool $force): void
    {
        [$north, $attic] = [$this->found(FolderFixture::class, 1), $this->found(FolderFixture::class, 3)];
        $this->session->forceDelete($attic);
        $this->flushOnce();
        $document = $this->found(DocumentFixture::class, 10);
        $document->folder = $attic;
        $this->session->persist($attic);
        $force ? $this->session->forceDelete($north) : $this->session->remove($north);
        $this->flushOnce();

        self::assertSame([10, $attic->id, 'A', 4, 'there'], $this->documents()[0]);
        self::assertSame($force ? [] : [[20, 1, 'B', 1, 'deleted']], array_slice($this->documents(), 1));
    }

    /** The folder that it left holds it still, and has no id while it waits for its second row. */
    #[Test]
    #[TestWith([false], 'remove()')]
    #[TestWith([true], 'forceDelete()')]
    public function aDocumentThatLeftAFolderIsKeptWhenThatIsPersistedAndRemovedAgain(bool $force): void
    {
        $north = $this->found(FolderFixture::class, 1);
        self::assertCount(2, [...$north->documents]);
        $this->found(DocumentFixture::class, 10)->folderId = 2;
        $this->session->forceDelete($north);
        $this->flushOnce();
        $this->session->persist($north);
        $force ? $this->session->forceDelete($north) : $this->session->remove($north);
        $this->flushOnce();

        self::assertSame([[10, 2, 'A', 4, 'there']], $this->documents());
    }

    // ── What its cascade marks ───────────────────────────────────────────

    /**
     * It has no row to mark: the flush failed with a conflict, or marked the document that has the id 0.
     *
     * @param list<int> $others the ids of documents in no folder
     */
    #[Test]
    #[TestWith([[]], 'no document has the id 0')]
    #[TestWith([[0]], 'another document has the id 0')]
    public function aNewDocumentIsDeletedWithItsBinderAndStaysSo(array $others): void
    {
        foreach ($others as $id) {
            $this->connection->execute("INSERT INTO documents VALUES ({$id}, NULL, 'other', 0, NULL)");
        }
        $binder   = $this->found(BinderFixture::class, 1);
        $document = new DocumentFixture('C');
        $binder->documents = [...$binder->documents, $document];
        $this->softDelete($binder);
        $rows = [...array_map(static fn(int $id): array => [$id, null, 'other', 0, 'there'], $others), [10, 1, 'A', 4, 'deleted'], [20, 1, 'B', 1, 'deleted']];
        self::assertSame([$rows, true], [$this->documents(), $document->deletedAt !== null]);

        $this->session->restore($binder);
        $this->flushOnce();
        self::assertSame([$rows, 0], [$this->documents(), $document->id]);
    }

    /** It is inserted first, and marked like the others then. */
    #[Test]
    public function aNewDocumentThatWasPersistedGetsItsRow(): void
    {
        $binder = $this->found(BinderFixture::class, 2);
        $binder->documents = [new DocumentFixture('C')];
        $this->session->persist($binder);
        $this->softDelete($binder);

        self::assertSame([21, 2, 'C', 1, 'deleted'], $this->documents()[2]);
    }

    /** @return AbstractRepository<DocumentFixture> */
    private function withTrashed(): AbstractRepository
    {
        $documents = $this->session->getRepository(DocumentFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $documents);

        return $documents->withTrashed();
    }

    private function softDelete(Entity $entity): void
    {
        $this->session->remove($entity);
        $this->flushOnce();
    }

    /** @return list<array{mixed, mixed, mixed, mixed, string}> id, folder, title, version, and whether it is deleted */
    private function documents(): array
    {
        return array_map(
            static fn(array $row): array => [$row['id'], $row['folder_id'], $row['title'], $row['version'], $row['deleted_at'] === null ? 'there' : 'deleted'],
            $this->connection->fetchAll('SELECT * FROM documents ORDER BY id'),
        );
    }
}
