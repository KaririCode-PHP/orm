<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;

// ── OrmCode ──────────────────────────────────────────────────────────

/**
 * Every code the ORM throws, inside the block kariricode/exception's
 * registry holds for it, ORM 5200–5399 (CODE-BLOCKS.md). An exception
 * carries one case: getCode() returns its value and the message opens
 * with `[ORM_value]`, so a log line names the component and the failure.
 *
 * The comments group the cases by subsystem; SPEC-001 §13 lists each code
 * with its exception, factory and contract family.
 *
 * Preconditions: codes are stable API; a retired case is never reused,
 * and a new one takes a free value inside the block (ErrorCodeTable checks
 * the block and the prefix in tests/Conformance).
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Exception\MissingIdPropertyException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Column] public string $number;
 * }
 *
 * try {
 *     (new AttributeReader())->read(Order::class);
 * } catch (MissingIdPropertyException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::MissingIdProperty->value);
 * assert(str_starts_with($refused->getMessage(), '[ORM_5202]'));
 * ```
 *
 * References: ADR-019; SPEC-001 §13; Spec V4.3.3 §8.4; kariricode/exception
 * ErrorCode and CODE-BLOCKS.md.
 *
 * @api
 */
enum OrmCode: int implements ErrorCode
{
    // 5201–5210: mapping read from the attributes (MappingException)
    case MissingEntityAttribute = 5201;
    case MissingIdProperty = 5202;
    case AmbiguousId = 5203;
    case TableNotIntrospectable = 5204;
    case CircularEmbedded = 5205;
    case InvalidDiscriminatorMap = 5206;
    case UnknownRelation = 5207;
    case UnsupportedRelationType = 5208;
    case SoftDeleteColumnNotMapped = 5209;
    case NotAnEntity = 5210;

    // 5211–5215: hydration and type conversion (HydrationException)
    case PropertyNotWritable = 5211;
    case TypeConversionFailed = 5212;
    case UnknownType = 5213;
    case UnknownEnumCase = 5214;
    case ValueNotConvertible = 5215;

    // 5221–5229: statements and query definitions (QueryException, QueryDefinitionException)
    case QueryExecutionFailed = 5221;
    case InvalidOrderDirection = 5222;
    case CursorRequiresOrderBy = 5223;
    case BulkInsertNoColumns = 5224;
    case UnknownProperty = 5225;
    case UpsertNoConflictColumns = 5226;
    case InvalidIdentifier = 5227;
    case CompositeKeyNotSupported = 5228;
    case InvalidCompositeId = 5229;

    // 5230: pagination cursors (InvalidCursorException)
    case MalformedCursor = 5230;

    // 5231–5240: transactions, advisory locks, optimistic locking, retries and the outbox
    case CommitFailed = 5231;
    case RollbackFailed = 5232;
    case NoActiveTransaction = 5233;
    case AdvisoryLockNotAcquired = 5234;
    case VersionMismatch = 5235;
    case ReconnectInsideTransaction = 5236;
    case UnsupportedLock = 5237;
    case RetryNotAllowed = 5238;
    case OutboxRowChanged = 5239;
    case OutboxEventConflict = 5240;

    // 5241–5242: entities not found (EntityNotFoundException)
    case EntityNotFoundById = 5241;
    case EntityNotFoundBySpecification = 5242;

    // 5251–5253: soft delete (SoftDeleteException)
    case EntityAlreadyDeleted = 5251;
    case SoftDeleteColumnUnmapped = 5252;
    case EntityNotSoftDeletable = 5253;

    // 5261: read-only entities (ReadOnlyException)
    case ReadOnlyMutation = 5261;

    // 5271–5273: tenancy (TenancyException)
    case MissingTenantContext = 5271;
    case RlsActivationFailed = 5272;
    case TenantBoundary = 5273;

    // 5281–5282: connections (ConnectionException, ConnectionQuarantinedException)
    case ConnectionFailed = 5281;
    case ConnectionQuarantined = 5282;

    // 5291–5299: migrations (MigrationException)
    case MigrationLockNotAcquired = 5291;
    case MigrationExecutionFailed = 5292;
    case MigrationApplyFailed = 5293;
    case MigrationRevertFailed = 5294;
    case MigrationNotFound = 5295;
    case NothingToGenerate = 5296;
    case MigrationVersionTaken = 5297;
    case MigrationInTransaction = 5298;
    case MigrationFileNotWritten = 5299;

    // 5301–5302: specifications (SpecificationException)
    case UnsupportedSpecificationField = 5301;
    case InvalidSpecificationValue = 5302;

    // 5311–5312: repositories (RepositoryException)
    case EntityClassNotFound = 5311;
    case InvalidRepositoryClass = 5312;

    // 5321–5322: flush (FlushListenerException, BatchInsertMismatchException)
    case PostFlushListenerFailed = 5321;
    case BatchInsertMismatch = 5322;

    // 5331–5333: bulk operations, query safety and the outbox relay (QueryDefinitionException)
    case InvalidChunkSize = 5331;
    case UnsafeQuery = 5332;
    case InvalidRelayAttempts = 5333;

    // 5341–5355: mapping applied by ADR-018 and ADR-024 (MappingException)
    case UnknownIdStrategy = 5341;
    case SequenceNotSupported = 5342;
    case InvalidAllocationSize = 5343;
    case CacheableTenantScoped = 5344;
    case UnknownIndexColumn = 5345;
    case InvalidRelationOption = 5346;
    case NewEntityNotPersisted = 5347;
    case UnknownMorphType = 5348;
    case UnknownDiscriminatorValue = 5349;
    case InheritedPrivateProperty = 5350;
    case RootOnlyAttribute = 5351;
    case CyclicDependency = 5352;
    case MissingCompiledMapping = 5353;
    case UnsafeConstructorMapping = 5354;
    case EntityFileNotWritten = 5355;

    // 5361: service provider bindings (ServiceBindingException)
    case InvalidBinding = 5361;

    #[\Override]
    public static function prefix(): string
    {
        return 'ORM';
    }

    #[\Override]
    public static function block(): CodeBlock
    {
        return new CodeBlock(5200, 5399);
    }
}
