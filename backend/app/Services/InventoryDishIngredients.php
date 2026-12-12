<?php

namespace App\Services;

use App\Models\Dish;
use App\Models\DishRecipeVersion;
use App\Models\Ingredient;

class InventoryDishIngredients
{
    public function idsForDish(Dish $dish): array
    {
        return $this->forDish($dish)['ids'];
    }

    public function forDish(Dish $dish): array
    {
        $missing = [];
        $recipes = DishRecipeVersion::where('dish_id', $dish->dish_id)->whereIn('status', ['draft', 'published'])->orderByDesc('version')->get();
        $published = $recipes->firstWhere('status', 'published');
        $draft = $recipes->first(fn ($version) => $version->status === 'draft' && $version->version > ($published?->version ?? 0));
        $snapshot = $draft && app(DishRecipeDraftCompleteness::class)->isComplete($draft->snapshot) ? $draft->snapshot : null;
        if ($snapshot) {
            $rows = app(DraftIngredientResolver::class)->resolve($snapshot['ingredients']);
            $ids = collect($rows)->pluck('ingredient_id')->filter()->unique()->all();
            $missing = collect($rows)->filter(fn ($row) => empty($row['ingredient_id']))->map(fn ($row) => ['name_vi' => $row['name_vi'] ?? '', 'name_en' => $row['name_en'] ?? ''])->unique(fn ($row) => mb_strtolower(trim($row['name_vi']).'|'.trim($row['name_en'])))->values()->all();
        } elseif ($published) {
            $ids = $dish->ingredientRules()->pluck('ingredient_id')->all();
        } else {
            $ids = [];
        }
        return ['ids' => Ingredient::whereIn('ingredient_id', $ids)->orderBy('ingredient_id')->pluck('ingredient_id')->map(fn ($id) => (int) $id)->all(), 'missing_ingredients' => $missing];
    }
}
