<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── UnknownMorphTypeException ────────────────────────────────────────

/**
 * A polymorphic relation whose type column names neither a morph-map key nor
 * an entity class.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5348 (OrmCode::UnknownMorphType).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Mapping\MorphMap;
 * use KaririCode\ORM\Exception\OrmCode;
 * use KaririCode\ORM\Exception\UnknownMorphTypeException;
 *
 * try {
 *     (new MorphMap(['post' => 'App\\Post']))->classOf('video');
 * } catch (UnknownMorphTypeException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::UnknownMorphType->value);
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnknownMorphTypeException extends ConfigurationBase implements MappingException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnknownMorphType, message: $message, previous: $previous);
    }

    /** The stored type comes from a row: it is not repeated in the message (E-047). */
    public static function inRelation(): self
    {
        return new self('A polymorphic relation names a type that is neither in the morph map nor an entity class.');
    }
}
