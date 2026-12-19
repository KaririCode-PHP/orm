<?php

declare(strict_types=1);

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\AggregateRoot;
use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Event\DomainEventPublisher;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Support\SessionFactory;

require getenv('ORM_CHECKOUT') . '/vendor/autoload.php';

#[ORM\Entity(table: 'runtime_rows', rlsEnabled: true)]
final class RuntimeRow implements AggregateRoot
{
    /** @var list<DomainEvent> */
    private array $events = [];

    public function __construct(
        #[ORM\CompositeId(name: 'tenant_id', type: 'string')]
        public readonly string $tenantId,
        #[ORM\CompositeId(name: 'id', type: 'int')]
        public readonly int $id,
        #[ORM\Column]
        public readonly string $marker,
    ) {}

    public function placed(): void
    {
        $this->events[] = new RuntimeEvent("runtime:{$this->tenantId}:{$this->id}", $this->tenantId);
    }

    public function drainDomainEvents(): array
    {
        $events = $this->events;
        $this->events = [];
        return $events;
    }
}

final readonly class RuntimeEvent implements DomainEvent
{
    public function __construct(
        public string $eventId,
        public string $tenant,
        public string $eventType = 'runtime.placed',
        public DateTimeImmutable $occurredAt = new DateTimeImmutable('2026-12-19T00:00:00Z'),
    ) {}
}

final class IntentionalRollback extends RuntimeException {}

final class RuntimeApp
{
    private Connection $connection;
    private Session $session;
    private int $requests = 0;
    private int $published = 0;

    public function __construct()
    {
        $this->connection = new Connection(new ConnectionConfig(getenv('LAB_DSN'), 'kc_app', 'kc'));
        $this->session = SessionFactory::create($this->connection);
        $this->session->addFlushListener(new DomainEventPublisher(function (DomainEvent $event): void {
            ++$this->published;
        }));
    }

    /** @return array{int, array<string,mixed>} */
    public function handle(string $op, string $tenant, int $id): array
    {
        ++$this->requests;
        $previous = $this->published;
        $marker = null;
        $status = 200;
        try {
            $marker = $this->session->forTenant(static fn(): string => $tenant, static function (Session $session) use ($op, $tenant, $id): ?string {
                $repo = $session->getRepository(RuntimeRow::class);
                if ($op === 'read' || $op === 'missing' || $op === 'cross') {
                    $scope = $op === 'cross' ? ($tenant === 'a' ? 'b' : 'a') : $tenant;
                    return $repo->find(['tenant_id' => $scope, 'id' => $id])?->marker;
                }
                if ($op !== 'write' && $op !== 'rollback') {
                    throw new InvalidArgumentException('unknown fixture operation');
                }

                return $session->transactional(static function (Session $s) use ($op, $tenant, $id): string {
                    $row = new RuntimeRow(tenantId: $tenant, id: $id, marker: "{$tenant}:{$id}");
                    $row->placed();
                    $s->persist($row);
                    $s->flush();
                    if ($op === 'rollback') {
                        throw new IntentionalRollback('Controlled application failure after explicit flush');
                    }
                    return $row->marker;
                });
            });
        } catch (IntentionalRollback) {
            $status = 409;
        } catch (Throwable $error) {
            error_log($error::class . ': ' . $error->getMessage());
            $status = 500;
            $marker = $error::class;
        }
        return [$status, [
            'marker' => $marker, 'pid' => getmypid(), 'seq' => $this->requests,
            'published' => $this->published - $previous, 'transaction' => $this->connection->inTransaction(),
            'php_bytes' => memory_get_usage(), 'php_allocated' => memory_get_usage(true),
        ]];
    }
}
