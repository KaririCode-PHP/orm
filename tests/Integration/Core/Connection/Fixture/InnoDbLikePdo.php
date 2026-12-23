<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection\Fixture;

/**
 * SQLite that answers like InnoDB. The next statement that starts with
 * $deadlockAt costs the whole transaction, and an ALTER TABLE commits what is
 * open and fails. PDO learns neither from the error: until another answer it
 * takes the transaction for open, and commits and rolls back nothing.
 */
final class InnoDbLikePdo extends \PDO
{
    public string $deadlockAt = '';

    /** How often somebody asked with query(). */
    public int $questions = 0;

    private bool $heardNothing = false;

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    #[\Override]
    public function getAttribute(int $attribute): mixed
    {
        return $attribute === \PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
    }

    #[\Override]
    public function setAttribute(int $attribute, mixed $value): bool
    {
        return $attribute === \PDO::ATTR_EMULATE_PREPARES || parent::setAttribute($attribute, $value);
    }

    #[\Override]
    public function exec(string $statement): int|false
    {
        return str_starts_with($statement, 'SET ') ? 0 : parent::exec($statement);
    }

    /** @param array<array-key, mixed> $options */
    #[\Override]
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if ($this->deadlockAt !== '' && str_starts_with($query, $this->deadlockAt)) {
            $this->deadlockAt   = '';
            $this->heardNothing = parent::inTransaction() && parent::rollBack();

            throw new FailedStatement('40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction');
        }

        if (str_starts_with($query, 'ALTER TABLE')) {
            $this->heardNothing = parent::inTransaction() && parent::commit();

            throw new FailedStatement('42000', 1091, "Can't DROP COLUMN; check that it exists");
        }

        $this->heardNothing = false;

        return parent::prepare($query, $options);
    }

    #[\Override]
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        ++$this->questions;
        $this->heardNothing = false;

        return parent::query($query);
    }

    #[\Override]
    public function inTransaction(): bool
    {
        return $this->heardNothing || parent::inTransaction();
    }

    #[\Override]
    public function commit(): bool
    {
        return $this->endNothing() || parent::commit();
    }

    #[\Override]
    public function rollBack(): bool
    {
        return $this->endNothing() || parent::rollBack();
    }

    private function endNothing(): bool
    {
        [$ended, $this->heardNothing] = [$this->heardNothing, false];

        return $ended;
    }
}
