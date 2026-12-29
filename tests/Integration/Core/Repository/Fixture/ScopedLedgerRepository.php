<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository\Fixture;

use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedNoteFixture;

/**
 * A query of its own on a tenant-scoped table.
 *
 * @extends AbstractRepository<ScopedNoteFixture>
 */
final class ScopedLedgerRepository extends AbstractRepository
{
    protected function entityClass(): string
    {
        return ScopedNoteFixture::class;
    }

    /** @return list<ScopedNoteFixture> */
    public function ofEveryTenant(): array
    {
        return $this->query('SELECT * FROM wt_notes');
    }
}
