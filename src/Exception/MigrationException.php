<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

// ── MigrationException ───────────────────────────────────────────────

/**
 * A migration that could not be locked, applied, reverted, found or
 * generated. One `catch` of it takes every class of its block.
 *
 * Codes 5291–5299, family Runtime: one final class per code
 * (MigrationApplyFailedException, MigrationExecutionFailedException,
 * MigrationFileNotWrittenException, MigrationInTransactionException,
 * MigrationLockNotAcquiredException, MigrationNotFoundException,
 * MigrationRevertFailedException, MigrationVersionTakenException,
 * NothingToGenerateException), each built by its named constructors
 * (ADR-022).
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace; messages never repeat request data (E-047).
 *
 * Thread-safety: an interface; no state.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\DatabaseConnection;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Migration\Migration;
 * use KaririCode\ORM\Core\Migration\MigrationExecutor;
 * use KaririCode\ORM\Core\Migration\MigrationRepository;
 * use KaririCode\ORM\Exception\MigrationApplyFailedException;
 * use KaririCode\ORM\Exception\MigrationException;
 *
 * final class AddOrderNote implements Migration
 * {
 *     public function version(): string { return '20261206_100000_000000'; }
 *     public function description(): string { return 'Add a note to orders'; }
 *     public function up(DatabaseConnection $connection): void
 *     {
 *         $connection->execute('ALTER TABLE orders ADD COLUMN note TEXT');
 *     }
 *     public function down(DatabaseConnection $connection): void
 *     {
 *         $connection->execute('SELECT 1');
 *     }
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $executor = new MigrationExecutor($db, new MigrationRepository($db));
 *
 * try {
 *     $executor->migrate([new AddOrderNote()]);
 * } catch (MigrationException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused instanceof MigrationApplyFailedException);
 * ```
 *
 * References: ADR-019, ADR-022; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @api
 */
interface MigrationException extends OrmException {}
