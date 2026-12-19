<?php

declare(strict_types=1);

namespace OrmBench\Pg;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\PostgresConnection;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Query\SqlFragment;
use KaririCode\ORM\Core\Specification\RawFragmentSpecification;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Support\SessionFactory;

final class InjectedRollback extends \RuntimeException {}

/** Each adapter uses its own transaction API on the very same PDO as its shared SQL. */
abstract class Store
{
    public function __construct(protected readonly \PDO $pdo) {}

    abstract protected function begin(): void;
    abstract protected function commit(): void;
    abstract protected function rollback(): void;
    abstract protected function reset(): void;

    /** @return list<array{id:int,available:int}> */
    abstract protected function page(int $tenant, int $after): array;
    abstract protected function write(Reservation $reservation, int $remaining): void;

    /** Driver lane: same statement, tenant policy, parameters and consumption. */
    public function replayScan(int $tenant, int $rows): array
    {
        $this->begin();
        try {
            $this->sql("SELECT set_config('kcbench.tenant', CAST(? AS text), true)", [$tenant]);
            $sql = 'SELECT id, tenant_id, available FROM stock WHERE tenant_id = ? AND id <= ? ORDER BY id';
            $values = [$tenant, $tenant * Database::TENANT_STRIDE + $rows];
            $start = hrtime(true);
            $result = $this->driverRows($sql, $values);
            $ms = (hrtime(true) - $start) / 1e6;
            $this->commit();
            Bench::expect(count($result) === $rows && (int) array_sum(array_column($result, 'available')) === Database::INITIAL_STOCK * $rows, 'Fixed SQL result mismatch.');
            return ['ms' => $ms, 'rows' => count($result)];
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->rollback();
            }
            throw $error;
        } finally {
            $this->reset();
        }
    }

    protected function driverRows(string $sql, array $values): array
    {
        return $this->sql($sql, $values)->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @param list<int|string> $parameters */
    protected function sql(string $sql, array $parameters): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        foreach ($parameters as $index => $value) {
            $statement->bindValue($index + 1, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $statement->execute();

        return $statement;
    }

    public function run(string $operation, int $tenant, int $value, int $key, int $quantity = 1): array
    {
        $this->begin();
        try {
            $this->sql("SELECT set_config('kcbench.tenant', CAST(? AS text), true)", [$tenant]);
            $result = match ($operation) {
                'read' => ['status' => 'listed', 'items' => $this->page($tenant, $value)],
                'buy', 'rollback' => $this->reserve($tenant, $value, $key, $quantity, $operation === 'rollback'),
                default => throw new \InvalidArgumentException('Unknown workload operation.'),
            };
            $this->commit();

            return $result;
        } catch (InjectedRollback) {
            $this->rollback();

            return ['status' => 'rolled_back'];
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->rollback();
            }
            throw $error;
        } finally {
            $this->reset();
        }
    }

    private function reserve(int $tenant, int $stockId, int $key, int $quantity, bool $injectFailure): array
    {
        // Transaction-scoped serialization of the same request key across workers.
        $this->sql('SELECT pg_advisory_xact_lock(CAST(? AS integer), CAST(? AS integer))', [$tenant, $key]);
        $id = $tenant * Database::REQUEST_STRIDE + $key;
        $existing = $this->sql(
            'SELECT stock_id, quantity FROM reservations WHERE tenant_id = ? AND id = ?',
            [$tenant, $id],
        )->fetch(\PDO::FETCH_ASSOC);
        if ($existing !== false) {
            return ['status' => ((int) $existing['stock_id'] === $stockId && (int) $existing['quantity'] === $quantity) ? 'replayed' : 'conflict'];
        }

        $available = $this->sql('SELECT available FROM stock WHERE tenant_id = ? AND id = ? FOR UPDATE', [$tenant, $stockId])->fetchColumn();
        if ($available === false) {
            return ['status' => 'not_found'];
        }
        if ((int) $available < $quantity) {
            return ['status' => 'out_of_stock'];
        }

        $this->write(new Reservation($id, $tenant, $stockId, $quantity), (int) $available - $quantity);
        $this->sql('INSERT INTO outbox (id,tenant_id,quantity) VALUES (?,?,?)', [$id, $tenant, $quantity]);

        // Both business writes and outbox have hit the database before the failure.
        if ($injectFailure) {
            throw new InjectedRollback();
        }

        return ['status' => 'created'];
    }
}

final class PdoStore extends Store
{
    protected function begin(): void
    {
        $this->pdo->beginTransaction();
    }
    protected function commit(): void
    {
        $this->pdo->commit();
    }
    protected function rollback(): void
    {
        $this->pdo->rollBack();
    }
    protected function reset(): void {}

    protected function page(int $tenant, int $after): array
    {
        $rows = $this->sql('SELECT id, available FROM stock WHERE tenant_id = ? AND id > ? ORDER BY id LIMIT 21', [$tenant, $after])->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(static fn(array $row): array => ['id' => (int) $row['id'], 'available' => (int) $row['available']], array_slice($rows, 0, 20));
    }

    protected function write(Reservation $r, int $remaining): void
    {
        $this->sql('UPDATE stock SET available = ? WHERE tenant_id = ? AND id = ?', [$remaining, $r->tenant, $r->stockId]);
        $this->sql('INSERT INTO reservations (id,tenant_id,stock_id,quantity) VALUES (?,?,?,?)', [$r->id, $r->tenant, $r->stockId, $r->quantity]);
    }
}

final class KaririStore extends Store
{
    private readonly Connection $db;
    private readonly Session $session;

    public function __construct(\PDO $pdo)
    {
        parent::__construct($pdo);
        $this->db = new Connection(static fn(): \PDO => $pdo);
        $this->session = SessionFactory::create($this->db);
    }

    protected function begin(): void
    {
        $this->db->beginTransaction();
    }
    protected function commit(): void
    {
        $this->db->commit();
    }
    protected function rollback(): void
    {
        $this->db->rollBack();
    }
    protected function reset(): void
    {
        $this->session->clear();
    }
    protected function driverRows(string $sql, array $values): array
    {
        return $this->db->fetchAll($sql, $values);
    }

    protected function page(int $tenant, int $after): array
    {
        // RLS is enforced by the shared PostgreSQL policy, not by per-library defaults.
        $spec = new RawFragmentSpecification(SqlFragment::of('tenant_id = :tenant AND id > :after', ['tenant' => $tenant, 'after' => $after]));
        $page = $this->session->getRepository(Stock::class)->paginate($spec, 20);

        return array_map(static fn(Stock $stock): array => ['id' => $stock->id, 'available' => $stock->available], $page->items);
    }

    protected function write(Reservation $r, int $remaining): void
    {
        $stock = $this->session->getRepository(Stock::class)->get($r->stockId);
        $stock->available = $remaining;
        $this->session->persist($r);
        $this->session->flush();
    }
}

final class DoctrineStore extends Store
{
    private readonly EntityManager $em;

    public function __construct(string $schema)
    {
        $c = DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => Database::env('ORM_BENCH_HOST', '127.0.0.1'),
            'port' => Database::env('ORM_BENCH_PORT', '5432'),
            'dbname' => Database::dbName(),
            'user' => Database::env('ORM_BENCH_APP_USER'),
            'password' => Database::env('ORM_BENCH_APP_PASSWORD', ''),
            'driverOptions' => [\PDO::ATTR_EMULATE_PREPARES => false, \Pdo\Pgsql::ATTR_DISABLE_PREPARES => false],
        ]);
        $pdo = $c->getNativeConnection();
        if (!$pdo instanceof \PDO) {
            throw new \RuntimeException('Doctrine did not instantiate PDO.');
        }
        parent::__construct($pdo);
        Database::configureApp($pdo);
        Database::scope($pdo, $schema);
        $config = ORMSetup::createAttributeMetadataConfig([__DIR__], true);
        $config->enableNativeLazyObjects(true);
        $this->em = new EntityManager($c, $config);
    }

    protected function begin(): void
    {
        $this->em->getConnection()->beginTransaction();
    }
    protected function commit(): void
    {
        $this->em->getConnection()->commit();
    }
    protected function rollback(): void
    {
        $this->em->getConnection()->rollBack();
    }
    protected function reset(): void
    {
        $this->em->clear();
    }
    protected function driverRows(string $sql, array $values): array
    {
        return $this->em->getConnection()->executeQuery($sql, $values, [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER])->fetchAllAssociative();
    }

    protected function page(int $tenant, int $after): array
    {
        $rows = $this->em->createQuery('SELECT s FROM ' . Stock::class . ' s WHERE s.tenant = :tenant AND s.id > :after ORDER BY s.id')
            ->setParameter('tenant', $tenant)->setParameter('after', $after)->setMaxResults(21)->getResult();

        return array_map(static fn(Stock $stock): array => ['id' => $stock->id, 'available' => $stock->available], array_slice($rows, 0, 20));
    }

    protected function write(Reservation $r, int $remaining): void
    {
        $stock = $this->em->find(Stock::class, $r->stockId);
        if (!$stock instanceof Stock) {
            throw new \RuntimeException('Locked stock could not be hydrated.');
        }
        $stock->available = $remaining;
        $this->em->persist($r);
        $this->em->flush();
    }
}

final class EloquentStore extends Store
{
    private readonly PostgresConnection $db;

    public function __construct(\PDO $pdo)
    {
        parent::__construct($pdo);
        $this->db = new PostgresConnection($pdo, Database::dbName());
        $resolver = new ConnectionResolver(['bench' => $this->db]);
        $resolver->setDefaultConnection('bench');
        EloquentStock::setConnectionResolver($resolver);
    }

    protected function begin(): void
    {
        $this->db->beginTransaction();
    }
    protected function commit(): void
    {
        $this->db->commit();
    }
    protected function rollback(): void
    {
        $this->db->rollBack();
    }
    protected function reset(): void {}

    protected function driverRows(string $sql, array $values): array
    {
        return array_map(static fn(object $row): array => (array) $row, $this->db->select($sql, $values));
    }

    protected function page(int $tenant, int $after): array
    {
        $rows = EloquentStock::query()->where('tenant_id', $tenant)->where('id', '>', $after)->orderBy('id')->limit(21)->get()->all();

        return array_map(static fn(EloquentStock $stock): array => ['id' => (int) $stock->getKey(), 'available' => (int) $stock->getAttribute('available')], array_slice($rows, 0, 20));
    }

    protected function write(Reservation $r, int $remaining): void
    {
        $stock = EloquentStock::query()->findOrFail($r->stockId);
        $stock->setAttribute('available', $remaining);
        if (!$stock->save() || !EloquentReservation::query()->create([
            'id' => $r->id, 'tenant_id' => $r->tenant, 'stock_id' => $r->stockId, 'quantity' => $r->quantity,
        ])->exists) {
            throw new \RuntimeException('Eloquent did not persist the reservation.');
        }
    }
}
