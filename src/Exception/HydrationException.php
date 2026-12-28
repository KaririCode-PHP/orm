<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

// ── HydrationException ───────────────────────────────────────────────

/**
 * A row the hydrator cannot turn into an entity. One `catch` of it takes
 * every class of its block.
 *
 * Codes 5211–5215, family Runtime: one final class per code
 * (PropertyNotWritableException, TypeConversionFailedException,
 * UnknownEnumCaseException, UnknownTypeException,
 * ValueNotConvertibleException), each built by its named constructors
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
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Exception\HydrationException;
 * use KaririCode\ORM\Exception\TypeConversionFailedException;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public DateTimeImmutable $placedAt;
 * }
 *
 * $metadata = (new AttributeReader())->read(Order::class);
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 *
 * try {
 *     $hydrator->hydrate($metadata, ['id' => 1, 'placed_at' => 'not a date']);
 * } catch (HydrationException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused instanceof TypeConversionFailedException);
 * ```
 *
 * References: ADR-019, ADR-022; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @api
 */
interface HydrationException extends OrmException {}
