<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IngredientReservation extends Model
{
    protected $table = 'ingredient_stock_reservations';
    protected $primaryKey = 'reservation_id';

    protected $fillable = [
        'order_id',
        'ingredient_id',
        'unit_code',
        'stock_date',
        'quantity',
        'status', 'reserved_by', 'release_reason', 'released_by', 'consumed_by', 'released_at', 'consumed_at',
    ];

    protected $casts = [
        'quantity' => 'decimal:3', 'released_at' => 'datetime', 'consumed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $reservation): void {
            foreach (['order_id', 'ingredient_id', 'unit_code', 'quantity', 'reserved_by'] as $field) {
                if ($reservation->isDirty($field)) throw new \LogicException('Reservation requirements are immutable.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Reservation history is retained.'));
    }

    public function allocations()
    {
        return $this->hasMany(IngredientReservationAllocation::class, 'reservation_id', 'reservation_id');
    }
}
