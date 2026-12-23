<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Connection\Fixture;

/**
 * SQLite that gives up a transaction like PostgreSQL. After a statement that
 * fails it refuses every other one until a rollback, and a COMMIT rolls back
 * without a word. It says of its connection what the test wants.
 */
final class PostgreSqlLikePdo extends \PDO
{
    public bool $isLost = false;

    private bool $isAborted = false;

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    #[\Override]
    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            \PDO::ATTR_DRIVER_NAME => 'pgsql',
            \PDO::ATTR_CONNECTION_STATUS => $this->isLost ? 'Bad connection.' : 'Connection OK; waiting to send.',
            default => parent::getAttribute($attribute),
        };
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
        if (str_starts_with($query, 'never sent')) {
            throw $query === 'never sent' ? new FailedStatement('HY093', 0, 'Invalid parameter number') : new \PDOException($query);
        }

        if (str_starts_with($query, 'ROLLBACK TO')) {
            $this->isAborted = false;
        }

        if ($this->isAborted) {
            throw new FailedStatement('25P02', 7, 'current transaction is aborted, commands ignored until end of transaction block');
        }

        try {
            return parent::prepare($query, $options);
        } catch (\PDOException $error) {
            $this->isAborted = $this->inTransaction();

            throw new FailedStatement('42P01', 7, $error->getMessage());
        }
    }

    #[\Override]
    public function commit(): bool
    {
        return $this->isAborted ? $this->rollBack() : parent::commit();
    }

    #[\Override]
    public function rollBack(): bool
    {
        $this->isAborted = false;

        return parent::rollBack();
    }
}
