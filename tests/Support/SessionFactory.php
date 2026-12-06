<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Support;

use KaririCode\ORM\Cache\EntityCache;
use KaririCode\ORM\Cache\NullCache;
use KaririCode\ORM\Behavior\BehaviorRegistry;
use KaririCode\ORM\Behavior\TimestampableBehavior;
use KaririCode\ORM\Connection\Connection;
use KaririCode\ORM\Connection\TenantConnectionFactory;
use KaririCode\ORM\Session;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Hydration\TypeRegistry;
use KaririCode\ORM\Identity\IdentityMap;
use KaririCode\ORM\Mapping\AttributeReader;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Outbox\OutboxWriter;
use KaririCode\ORM\Relation\RelationLoader;
use KaririCode\ORM\Repository\RepositoryFactory;
use KaririCode\ORM\Tenancy\TenantContext;
use KaririCode\ORM\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\UnitOfWork\UnitOfWork;

// ── SessionFactory ───────────────────────────────────────────────────

/** Wires the full ORM stack exactly as the bootstrap example in Session does. */
final class SessionFactory
{
    /** @param BehaviorRegistry|null $behaviors null registers Timestampable alone */
    public static function create(Connection $connection, ?BehaviorRegistry $behaviors = null, EntityCache $cache = new NullCache()): Session
    {
        $context     = new TenantContext();
        $metadata    = new MetadataRegistry(new AttributeReader());
        $hydrator    = new ReadonlyHydrator(new TypeRegistry());
        $identityMap = new IdentityMap();
        $behaviors ??= self::timestampable();

        $uow    = new UnitOfWork($connection, $metadata, $identityMap, $hydrator, new SnapshotComparer($hydrator), new OutboxWriter(), $behaviors, cache: $cache);
        $loader = (new RelationLoader($metadata, $hydrator, $identityMap, $connection))->withUnitOfWork($uow);
        $repos  = new RepositoryFactory($connection, new TenantConnectionFactory($connection, $context), $metadata, $hydrator, $identityMap, $uow, $loader, cache: $cache);

        return new Session($connection, $uow, $identityMap, $repos, $context, $metadata, $hydrator, $loader);
    }

    public static function timestampable(): BehaviorRegistry
    {
        $behaviors = new BehaviorRegistry();
        $behaviors->register(new TimestampableBehavior());

        return $behaviors;
    }
}
