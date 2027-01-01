<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Support;

use KaririCode\ORM\Core\Cache\EntityCache;
use KaririCode\ORM\Core\Cache\NullCache;
use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Core\Behavior\TimestampableBehavior;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
use KaririCode\ORM\Session;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Mapping\MorphMap;
use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Core\Query\Scope\ScopeRegistry;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\Repository\RepositoryFactory;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;

// ── SessionFactory ───────────────────────────────────────────────────

/** Wires the full ORM stack exactly as the bootstrap example in Session does. */
final class SessionFactory
{
    /** @param BehaviorRegistry|null $behaviors null registers Timestampable alone */
    public static function create(Connection $connection, ?BehaviorRegistry $behaviors = null, EntityCache $cache = new NullCache(), ?\KaririCode\ORM\Core\Logging\OrmTelemetry $telemetry = null, ScopeRegistry $scopes = new ScopeRegistry(), MorphMap $morphs = new MorphMap()): Session
    {
        $context     = new TenantContext();
        $metadata    = new MetadataRegistry(new AttributeReader(), $morphs);
        $hydrator    = new ReadonlyHydrator(new TypeRegistry());
        $identityMap = new IdentityMap($telemetry);
        $behaviors ??= self::timestampable();

        $uow    = new UnitOfWork($connection, $metadata, $identityMap, $hydrator, new SnapshotComparer($hydrator), new OutboxWriter(), $behaviors, cache: $cache);
        $loader = (new RelationLoader($metadata, $hydrator, $identityMap, $connection))->withUnitOfWork($uow);
        $repos  = new RepositoryFactory(new TenantConnectionFactory($connection, $context), $metadata, $hydrator, $identityMap, $uow, $loader, $scopes, $cache);

        return new Session($connection, $uow, $identityMap, $repos, $context, $loader);
    }

    public static function timestampable(): BehaviorRegistry
    {
        $behaviors = new BehaviorRegistry();
        $behaviors->register(new TimestampableBehavior());

        return $behaviors;
    }
}
