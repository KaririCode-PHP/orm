<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\ExceptionInterface;

// ── OrmException ─────────────────────────────────────────────────────

/**
 * Marker of every exception kariricode/orm throws, so a caller can catch
 * the whole package.
 *
 * Each concrete exception extends the kariricode/exception base of exactly
 * one kariricode/contract family, which the application edge maps to a
 * response: Validation 422, NotFound 404, Protocol 400, Configuration and
 * Runtime 500 or 503. It carries an OrmCode case: getCode() returns its
 * value, in 5200–5399, the ORM's block in the ecosystem registry, and the
 * message opens with `[ORM_value]`; the 4.x codes 9000–9499 collided with
 * other components and are retired.
 *
 * Preconditions: implementations are final, built by named factories, and
 * never echo input values in messages (E-047).
 *
 * Thread-safety: exceptions are immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Exception\OrmException;
 * use KaririCode\ORM\Exception\UnknownTypeException;
 *
 * try {
 *     (new TypeRegistry())->get('point');
 * } catch (OrmException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused instanceof UnknownTypeException);
 * ```
 *
 * References: ADR-015, ADR-019; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @since 4.7.0 (was an abstract class extending \RuntimeException)
 *
 * @api
 */
interface OrmException extends ExceptionInterface {}
