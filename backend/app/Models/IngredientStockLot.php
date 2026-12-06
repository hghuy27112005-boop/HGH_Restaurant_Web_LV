<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IngredientStockLot extends Model
{
    protected $table = 'ingredient_stock_lots';
    protected $primaryKey = 'inventory_lot_id';

    protected $fillable = [
        'ingredient_stock_id', 'lot_type', 'batch_code', 'received_at', 'expiry_date',
        'purchase_quantity', 'purchase_unit', 'purchase_to_stock_factor', 'purchase_cost', 'quantity_received',
        'quantity_remaining', 'cost_per_stock_unit', 'created_by',
    ];

    protected $casts = [
        'received_at' => 'datetime', 'expiry_date' => 'date',
        'purchase_quantity' => 'decimal:3', 'purchase_cost' => 'decimal:2',
        'purchase_to_stock_factor' => 'decimal:4',
        'quantity_received' => 'decimal:3', 'quantity_remaining' => 'decimal:3',
        'cost_per_stock_unit' => 'decimal:4',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $lot): void {
            foreach (['ingredient_stock_id', 'lot_type', 'batch_code', 'received_at', 'expiry_date', 'purchase_quantity', 'purchase_unit', 'purchase_to_stock_factor', 'purchase_cost', 'quantity_received', 'cost_per_stock_unit', 'created_by'] as $field) {
                if ($lot->isDirty($field)) {
                    throw new \LogicException('Inventory lot receipt and cost details are immutable. Correct them with a ledger reversal and a new receipt.');
                }
            }
        });
        static::deleting(fn () => throw new \LogicException('Inventory lots are retained for audit history.'));
    }

    public function stock()
    {
        return $this->belongsTo(IngredientStock::class, 'ingredient_stock_id', 'ingredient_stock_id');
    }

    public function allocations()
    {
        return $this->hasMany(IngredientReservationAllocation::class, 'inventory_lot_id', 'inventory_lot_id');
    }

    public function transactions()
    {
        return $this->hasMany(IngredientStockTransaction::class, 'inventory_lot_id', 'inventory_lot_id');
    }
}
