<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Sequence;

use KaririCode\ORM\Exception\MappingException;
use KaririCode\ORM\Tests\Integration\Sequence\Fixture\InvoiceFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── SqliteSequenceIdTest ─────────────────────────────────────────────

/** SQLite has no sequences: persisting a sequence-id entity is refused at once. */
final class SqliteSequenceIdTest extends TestCase
{
    #[Test]
    public function persistRefusesASequenceIdOnSqlite(): void
    {
        $session = SessionFactory::create(Databases::sqlite());

        try {
            $session->persist(new InvoiceFixture('INV-1'));
            self::fail('SQLite gave a sequence id');
        } catch (MappingException $e) {
            self::assertSame(5342, $e->getCode());
            self::assertStringContainsString('sqlite', $e->getMessage());
        }
    }
}
