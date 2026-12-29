<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Exception\NoActiveTransactionException;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\PublisherFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── CallsThatNeedATransactionTest ────────────────────────────────────

/** Outside a transaction a row lock and a commit are refused with a text that fits both. */
final class CallsThatNeedATransactionTest extends TestCase
{
    private const string MESSAGE = 'This call needs an open transaction, and none is active.';

    #[Test]
    public function lockingARowIsRefused(): void
    {
        $repository = SessionFactory::create(Databases::sqlite())->getRepository(PublisherFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $repository);

        $this->expectException(NoActiveTransactionException::class);
        $this->expectExceptionMessage(self::MESSAGE);
        $repository->lock(1);
    }

    #[Test]
    public function committingIsRefused(): void
    {
        $this->expectException(NoActiveTransactionException::class);
        $this->expectExceptionMessage(self::MESSAGE);
        Databases::sqlite()->commit();
    }
}
