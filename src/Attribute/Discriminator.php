<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

use KaririCode\ORM\Exception\InvalidDiscriminatorMapException;

// ── Discriminator ────────────────────────────────────────────────────

/**
 * Single Table Inheritance: declared with #[Entity] on the root of a class
 * hierarchy whose classes share the root's table, it names the
 * discriminator column and maps its values to the hierarchy's classes.
 *
 * A row is hydrated as the class its value names; an INSERT writes the
 * value of the entity's class; a query for a class selects the values of
 * that class and its subclasses, the root's included, so a row of a value
 * the map lacks is never read. A row has one instance whichever class
 * finds it, and the subclasses take the root's table, soft delete and
 * cache region (SPEC-001 §3.4).
 *
 * Preconditions: the map names the root or its subclasses and gives every
 * concrete class a value (InvalidDiscriminatorMapException); subclasses repeat neither
 * this attribute nor #[Entity] (5351).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Discriminator;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 *
 * #[Entity(table: 'payments')]
 * #[Discriminator(column: 'kind', map: ['card' => CardPayment::class, 'pix' => PixPayment::class])]
 * abstract class Payment implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 * final class CardPayment extends Payment {}
 * final class PixPayment extends Payment {}
 *
 * $metadata = new MetadataRegistry(new AttributeReader());
 * $row = $metadata->forRow($metadata->get(Payment::class), ['id' => 1, 'kind' => 'pix']);
 *
 * assert($row->class === PixPayment::class && $row->table === 'payments');
 * ```
 *
 * References: ADR-018; SPEC-001 §3.1, §3.4.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Discriminator
{
    /** @param array<int|string, class-string> $map values to classes; a numeric value becomes an integer key */
    public function __construct(
        public readonly string $column,
        public readonly array $map,
    ) {}
}
