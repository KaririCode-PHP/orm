<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\Repository;

use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\MemoFixture;

/** @extends AbstractRepository<MemoFixture> */
final class MemoFixtureRepository extends AbstractRepository
{
    protected function entityClass(): string
    {
        return MemoFixture::class;
    }

    /** @return list<MemoFixture> */
    public function starred(int $least): array
    {
        return $this->query('SELECT * FROM rp_memos WHERE star_count >= :least AND deleted_at IS NULL ORDER BY id', ['least' => $least]);
    }
}
