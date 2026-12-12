<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IngredientReservationAllocation extends Model
{
    protected $table = 'ingredient_reservation_allocations';
    protected $primaryKey = 'allocation_id';

    protected $fillable = ['reservation_id', 'inventory_lot_id', 'order_item_id', 'quantity', 'cost_per_stock_unit_snapshot', 'status', 'released_at', 'consumed_at', 'held_available_before', 'held_available_after', 'released_available_before', 'released_available_after'];
    protected $casts = [
        'quantity' => 'decimal:3', 'cost_per_stock_unit_snapshot' => 'decimal:6',
        'held_available_before' => 'decimal:3', 'held_available_after' => 'decimal:3',
        'released_available_before' => 'decimal:3', 'released_available_after' => 'decimal:3',
        'released_at' => 'datetime', 'consumed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $allocation): void {
            foreach (['reservation_id', 'inventory_lot_id', 'order_item_id', 'quantity', 'cost_per_stock_unit_snapshot', 'held_available_before', 'held_available_after'] as $field) {
                if ($allocation->isDirty($field)) throw new \LogicException('Reservation lot allocation details are immutable.');
            }
            foreach (['released_available_before', 'released_available_after'] as $field) {
                if ($allocation->getOriginal($field) !== null && $allocation->isDirty($field)) throw new \LogicException('Recorded release balances are immutable.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Reservation allocations are retained for audit history.'));
    }

    public function reservation()
    {
        return $this->belongsTo(IngredientReservation::class, 'reservation_id', 'reservation_id');
    }

    public function lot()
    {
        return $this->belongsTo(IngredientStockLot::class, 'inventory_lot_id', 'inventory_lot_id');
    }

    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id', 'order_item_id');
    }
}
