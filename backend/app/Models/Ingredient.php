<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ingredient extends Model
{
    protected $table = 'ingredients';
    protected $primaryKey = 'ingredient_id';

    protected $fillable = [
        'ingredient_key',
        'ingredient_name',
        'ingredient_group',
        'ingredient_name_vi',
        'aliases',
        'is_add_on',
        'is_active',
        'quantity_category',
        'quantity_unit',
        'cost_per_unit',
        'quantity_step',
        'stock_kind', 'approval_status', 'purchase_unit', 'purchase_to_stock_factor',
        'preparation_basis', 'yield_percent',
    ];

    protected $casts = [
        'aliases' => 'array',
        'is_add_on' => 'boolean',
        'is_active' => 'boolean',
        'cost_per_unit' => 'decimal:4',
        'quantity_step' => 'decimal:2',
        'purchase_to_stock_factor' => 'decimal:4',
        'yield_percent' => 'decimal:3',
    ];

    public function stocks()
    {
        return $this->hasMany(IngredientStock::class, 'ingredient_id', 'ingredient_id');
    }

    public function dishRules()
    {
        return $this->hasMany(DishIngredientRule::class, 'ingredient_id', 'ingredient_id');
    }

    public function hasStockSettings(): bool
    {
        return $this->quantity_unit !== null || $this->cost_per_unit !== null
            || ($this->dish_rules_exists ?? $this->dishRules()->exists())
            || ($this->stocks_exists ?? $this->stocks()->exists());
    }
}
