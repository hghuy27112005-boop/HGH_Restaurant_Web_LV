<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    protected $table = 'order_items';
    protected $primaryKey = 'order_item_id';

    public $timestamps = true;

    protected $fillable = [
        'order_id',
        'dish_id',
        'quantity',
        'prepared_quantity',
        'unit_price',
        'price_tier',
        'ingredient_quantities_snapshot',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'prepared_quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'ingredient_quantities_snapshot' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $hidden = ['ingredient_quantities_snapshot'];

    // ============================================
    // RELATIONSHIPS
    // ============================================

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id', 'order_id');
    }

    public function dish()
    {
        return $this->belongsTo(Dish::class, 'dish_id', 'dish_id')->withTrashed();
    }

    public function review()
    {
        return $this->hasOne(Rating::class, 'order_item_id', 'order_item_id');
    }

    /** Internal-only inventory cost snapshot; the ingredient recipe snapshot remains hidden from customer APIs. */
    public function ingredientCostSnapshot(): array
    {
        if (!$this->exists || !$this->order_item_id) {
            return [
                'order_item_id' => null, 'total_cost' => null, 'known_cost_total' => 0.0,
                'cost_complete' => false, 'consumed_total_cost' => null,
                'consumed_cost_complete' => false, 'allocations' => [],
            ];
        }

        return app(\App\Services\InventoryLedgerService::class)
            ->orderItemCostSnapshot((int) $this->order_item_id);
    }
}
