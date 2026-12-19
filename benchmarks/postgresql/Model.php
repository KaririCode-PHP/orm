<?php

declare(strict_types=1);

namespace OrmBench\Pg;

use Doctrine\ORM\Mapping as Doctrine;
use Illuminate\Database\Eloquent\Model;
use KaririCode\ORM\Attribute as Kariri;
use KaririCode\ORM\Contract\Entity;

#[Doctrine\Entity, Doctrine\Table(name: 'stock')]
#[Kariri\Entity('stock')]
final class Stock implements Entity
{
    public function __construct(
        #[Doctrine\Id, Doctrine\Column(type: 'integer'), Kariri\Id]
        public readonly int $id,
        #[Doctrine\Column(name: 'tenant_id', type: 'integer'), Kariri\Column(name: 'tenant_id')]
        public readonly int $tenant,
        #[Doctrine\Column(type: 'integer'), Kariri\Column]
        public int $available,
    ) {}
}

#[Doctrine\Entity, Doctrine\Table(name: 'reservations')]
#[Kariri\Entity('reservations')]
final readonly class Reservation implements Entity
{
    public function __construct(
        #[Doctrine\Id, Doctrine\Column(type: 'integer'), Kariri\Id]
        public int $id,
        #[Doctrine\Column(name: 'tenant_id', type: 'integer'), Kariri\Column(name: 'tenant_id')]
        public int $tenant,
        #[Doctrine\Column(name: 'stock_id', type: 'integer'), Kariri\Column(name: 'stock_id')]
        public int $stockId,
        #[Doctrine\Column(type: 'integer'), Kariri\Column]
        public int $quantity,
    ) {}
}

final class EloquentStock extends Model
{
    protected $table = 'stock';
    public $timestamps = false;
    public $incrementing = false;
}

final class EloquentReservation extends Model
{
    protected $table = 'reservations';
    public $timestamps = false;
    public $incrementing = false;
    protected $guarded = [];
}
