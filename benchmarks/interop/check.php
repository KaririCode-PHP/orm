<?php

declare(strict_types=1);

use KaririCode\Database\Core\Connection\ConnectionRegistry;
use KaririCode\Database\ValueObject\ConnectionParams;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedNoteFixture;
use KaririCode\ORM\Tests\Support\SessionFactory;
use KaririCode\Tenancy\Core\Registry\TenantRegistry;
use KaririCode\Tenancy\ValueObject\TenantContext;
use KaririCode\Tenancy\ValueObject\TenantId;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/vendor/autoload.php';

$connections = new ConnectionRegistry(['orm' => new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:')]);
$db = new Connection($connections->get('orm')->nativeConnection(...));
$db->execute('CREATE TABLE wt_notes (id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, body TEXT NOT NULL)');
$session = SessionFactory::create($db);
$tenants = new TenantRegistry();
$ids = ['550e8400-e29b-41d4-a716-446655440000', '550e8400-e29b-41d4-a716-446655440001'];
foreach ($ids as $n => $id) {
    $tenant = TenantContext::forTenant(TenantId::fromString($id), 'tenant ' . $n);
    $tenants->run($tenant, static function () use ($tenants, $session, $id): void {
        $session->forTenant(
            static fn(): ?string => $tenants->current()->isActive() ? $tenants->current()->id->value : null,
            static function (Session $session) use ($id): void {
                $session->persist(new ScopedNoteFixture($id, $id, 'note'));
                $session->flush();
                $session->clear();
                $notes = $session->getRepository(ScopedNoteFixture::class)->findAll();
                if (count($notes) !== 1 || $notes[0]->tenantId !== $id) {
                    throw new RuntimeException('Tenant isolation failed');
                }
            },
        );
    });
    if ($session->tenantContext->isActive() || $tenants->hasContext()) {
        throw new RuntimeException('Tenant retained');
    }
}
echo "Database and Tenancy integration passed\n";
