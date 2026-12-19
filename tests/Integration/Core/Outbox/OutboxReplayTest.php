<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Outbox;

use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Exception\OutboxEventConflictException;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OutboxReplayTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function engines(): iterable
    {
        yield 'SQLite' => ['sqlite'];
        yield 'PostgreSQL' => ['pgsql'];
        yield 'MySQL-family' => ['mysql'];
    }

    #[Test]
    #[DataProvider('engines')]
    public function anEquivalentReplayIsAcceptedButDifferentDataRollsBackTheWholeBatch(string $engine): void
    {
        $db = match ($engine) {
            'pgsql' => Databases::pgsql($this),
            'mysql' => Databases::mysql($this),
            default => Databases::sqlite(),
        };

        $db->execute('DROP TABLE IF EXISTS orm_outbox');
        $payload = match ($engine) {
            'sqlite' => 'TEXT',
            'pgsql' => 'JSONB',
            default => 'JSON',
        };
        $db->execute("CREATE TABLE orm_outbox (event_id VARCHAR(40) PRIMARY KEY, event_type VARCHAR(40) NOT NULL, payload {$payload} NOT NULL, occurred_at VARCHAR(40) NOT NULL)");
        try {
            $writer = new OutboxWriter();
            $db->beginTransaction();
            $writer->writeAll($db, [new CollisionEvent('stable', ['number' => 1, 'labels' => ['a', 'b']])]);
            $db->commit();

            $db->beginTransaction();
            $writer->writeAll($db, [new CollisionEvent('stable', ['labels' => ['a', 'b'], 'number' => 1])]);
            $db->commit();
            self::assertCount(1, $db->fetchAll('SELECT event_id FROM orm_outbox'));

            $db->beginTransaction();
            try {
                $writer->writeAll($db, [
                    new CollisionEvent('new', ['number' => 1]),
                    new CollisionEvent('stable', ['labels' => ['b', 'a'], 'number' => 1]),
                ]);
                self::fail('The payload associated with this ID was changed.');
            } catch (OutboxEventConflictException $error) {
                self::assertSame(5240, $error->getCode());
            } finally {
                $db->rollBack();
            }

            self::assertSame([['event_id' => 'stable']], $db->fetchAll('SELECT event_id FROM orm_outbox'));
        } finally {
            $db->execute('DROP TABLE orm_outbox');
        }
    }
}
