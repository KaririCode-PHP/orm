<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\NicknameFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ValueComparatorTest ──────────────────────────────────────────────

/** #[Column(comparator)] decides whether a new value is a change (SPEC-001 §4.2). */
final class ValueComparatorTest extends TestCase
{
    #[Test]
    public function aValueThatTheComparatorCallsEqualIsNotWritten(): void
    {
        $connection = Databases::sqlite();
        $connection->execute('CREATE TABLE nicknames (id INTEGER PRIMARY KEY, nickname TEXT NOT NULL, city TEXT NOT NULL)');
        $session = SessionFactory::create($connection);
        $person  = new NicknameFixture(1, 'Bia', 'Crato');
        $session->persist($person);
        $session->flush();

        $person->nickname = 'BIA';
        self::assertFalse($session->isDirty($person));
        $person->city = 'CRATO';
        self::assertTrue($session->isDirty($person));
        $session->flush();
        self::assertSame(['nickname' => 'Bia', 'city' => 'CRATO'], $connection->fetchOne('SELECT nickname, city FROM nicknames'));

        $person->nickname = 'Ana';
        $session->flush();
        self::assertSame(['nickname' => 'Ana', 'city' => 'CRATO'], $connection->fetchOne('SELECT nickname, city FROM nicknames'));
    }
}
