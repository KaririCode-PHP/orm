<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

// ── SpecificationException ───────────────────────────────────────────

/**
 * A specification on a field or with a value the entity does not support.
 * One `catch` of it takes every class of its block.
 *
 * Codes 5301–5302, family Validation: one final class per code
 * (InvalidSpecificationValueException,
 * UnsupportedSpecificationFieldException), each built by its named
 * constructors (ADR-022).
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
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Query\SqlFragment;
 * use KaririCode\ORM\Core\Specification\AbstractSpecification;
 * use KaririCode\ORM\Exception\InvalidSpecificationValueException;
 * use KaririCode\ORM\Exception\SpecificationException;
 *
 * final class Order implements EntityContract {}
 *
 * final class StatusIs extends AbstractSpecification
 * {
 *     public function __construct(private readonly mixed $status)
 *     {
 *         if (!is_string($status)) {
 *             throw InvalidSpecificationValueException::forField('status', $status);
 *         }
 *     }
 *     public function isSatisfiedBy(EntityContract $entity): bool { return false; }
 *     public function toSqlFragment(): SqlFragment
 *     {
 *         return SqlFragment::of('status = :status', ['status' => $this->status]);
 *     }
 * }
 *
 * try {
 *     new StatusIs(['paid']);
 * } catch (SpecificationException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused instanceof InvalidSpecificationValueException);
 * ```
 *
 * References: ADR-019, ADR-022; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @api
 */
interface SpecificationException extends OrmException {}
