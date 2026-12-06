<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IngredientStock extends Model
{
    protected $table = 'ingredient_stocks';
    protected $primaryKey = 'ingredient_stock_id';

    protected $fillable = [
        'ingredient_id',
        'unit_code',
        'ingredient_key',
        'ingredient_name',
        'quantity_left',
    ];

    protected $casts = [
        'quantity_left' => 'decimal:3',
    ];

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class, 'ingredient_id', 'ingredient_id');
    }

    public function transactions()
    {
        return $this->hasMany(IngredientStockTransaction::class, 'ingredient_stock_id', 'ingredient_stock_id');
    }

    public function lots()
    {
        return $this->hasMany(IngredientStockLot::class, 'ingredient_stock_id', 'ingredient_stock_id');
    }

    public static function keyFor(string $name): string
    {
        return \App\Support\IngredientIdentity::key($name);
    }

    public static function getOrCreateForDate(string $name, string $date, string $language = 'vi', ?string $requestedUnit = null, ?int $ingredientId = null): self
    {
        $name = trim($name);
        $key = self::keyFor($name);
        $ingredient = ($ingredientId ? Ingredient::find($ingredientId) : null)
            ?? Ingredient::where('ingredient_key', $key)->first() ?? Ingredient::query()->get()->first(fn ($item) => collect([
            $item->ingredient_key, $item->ingredient_name, $item->ingredient_name_vi, ...($item->aliases ?? []),
        ])->filter()->contains(fn ($label) => self::keyFor($label) === $key));
        if (!$ingredient || $ingredient->approval_status !== 'approved') {
            throw \Illuminate\Validation\ValidationException::withMessages(['ingredient' => 'Ingredient is not approved in the inventory catalog.']);
        }
        $unitCode = $requestedUnit ?? $ingredient->quantity_unit;
        if (!in_array($unitCode, ['g', 'ml'], true) || $unitCode !== $ingredient->quantity_unit) {
            throw \Illuminate\Validation\ValidationException::withMessages(['unit' => 'Inventory unit must match the approved ingredient unit (g or ml).']);
        }
        return self::firstOrCreate(
            ['ingredient_id' => $ingredient->ingredient_id, 'unit_code' => $unitCode],
            [
                'ingredient_key' => $ingredient->ingredient_key,
                'ingredient_name' => $ingredient->ingredient_name ?? '',
                'quantity_left' => 0,
            ]
        );
    }
}
