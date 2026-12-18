<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

// ── MappingException ─────────────────────────────────────────────────

/**
 * Entity mapping that the ORM cannot use, found when it reads a class,
 * resolves a relation, introspects a table or hydrates a hierarchy. One
 * `catch` of it takes every class of its block.
 *
 * Codes 5201–5210 and 5341–5351, family Configuration: one final class per
 * code (AmbiguousIdException, CacheableTenantScopedException,
 * CircularEmbeddedException, InheritedPrivatePropertyException,
 * InvalidAllocationSizeException, InvalidDiscriminatorMapException,
 * InvalidRelationOptionException, MissingEntityAttributeException,
 * MissingIdPropertyException, NewEntityNotPersistedException,
 * NotAnEntityException, RootOnlyAttributeException,
 * SequenceNotSupportedException, SoftDeleteColumnNotMappedException,
 * TableNotIntrospectableException, UnknownDiscriminatorValueException,
 * UnknownIdStrategyException, UnknownIndexColumnException,
 * UnknownMorphTypeException, UnknownRelationException,
 * UnsupportedRelationTypeException), each built by its named constructors
 * (ADR-022).
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace; messages never repeat request data (E-047).
 *
 * Thread-safety: an interface; no state.
 *
 * Side effects: none.
 *
 * Example: `try { ... } catch (MappingException $e) { $log->error($e->getMessage()); }`
 *
 * References: ADR-019, ADR-022; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @api
 */
interface MappingException extends OrmException {}
