<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IngredientStockTransaction extends Model
{
    protected $table = 'ingredient_stock_transactions';
    protected $primaryKey = 'ingredient_transaction_id';

    protected $fillable = [
        'order_id',
        'ingredient_stock_id',
        'inventory_lot_id',
        'ingredient_name',
        'actor_user_id', 'transaction_type', 'unit_code', 'quantity', 'cost_per_stock_unit', 'reason', 'reference_code', 'reverses_transaction_id',
        'quantity_before',
        'quantity_deducted',
        'quantity_after',
        'created_at',
    ];

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Inventory ledger transactions are immutable.'));
        static::deleting(fn () => throw new \LogicException('Inventory ledger transactions are immutable.'));
    }

    protected $casts = [
        'quantity_before' => 'decimal:3', 'quantity_deducted' => 'decimal:3',
        'quantity_after' => 'decimal:3', 'quantity' => 'decimal:3', 'created_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id', 'order_id');
    }

    public function stock()
    {
        return $this->belongsTo(IngredientStock::class, 'ingredient_stock_id', 'ingredient_stock_id');
    }

    public function lot()
    {
        return $this->belongsTo(IngredientStockLot::class, 'inventory_lot_id', 'inventory_lot_id');
    }
}
