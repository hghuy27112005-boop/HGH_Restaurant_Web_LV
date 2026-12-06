<?php

namespace App\Services;

use App\Models\Dish;
use App\Models\DishIngredientRule;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Builds the admin recipe analyzer's ingredient rules from stored dish descriptions. */
class DishIngredientRuleService
{
    public function createRequiredRulesFromDishIngredients(Dish $dish): void
    {
        if ($dish->ingredientRules()->exists()) return;

        $englishIngredients = $this->splitIngredientList($dish->ingredients_en);
        $vietnameseIngredients = $this->splitIngredientList($dish->ingredients);
        $ingredientNames = $englishIngredients !== [] ? $englishIngredients : $vietnameseIngredients;
        if ($ingredientNames === []) return;

        DB::transaction(function () use ($dish, $ingredientNames, $englishIngredients, $vietnameseIngredients): void {
            if ($dish->ingredientRules()->exists()) return;

            $createdIngredientIds = [];
            foreach ($ingredientNames as $index => $name) {
                $ingredient = Ingredient::firstOrCreate(
                    ['ingredient_key' => IngredientStock::keyFor($name)],
                    [
                        'ingredient_name' => $englishIngredients[$index] ?? null,
                        'ingredient_group' => 'other',
                        'ingredient_name_vi' => $vietnameseIngredients[$index] ?? null,
                        'is_add_on' => false,
                        'approval_status' => 'pending',
                        'is_active' => false,
                    ]
                );

                if (!$ingredient->ingredient_name_vi && isset($vietnameseIngredients[$index])) {
                    $ingredient->ingredient_name_vi = $vietnameseIngredients[$index];
                    $ingredient->save();
                }

                DishIngredientRule::create([
                    'dish_id' => $dish->dish_id,
                    'ingredient_id' => $ingredient->ingredient_id,
                    'role' => 'required_replaceable',
                    'slot_key' => 'auto_' . $dish->dish_id . '_' . $index,
                    'sort_order' => $index,
                ]);
                $createdIngredientIds[] = (int) $ingredient->ingredient_id;
            }

            app(DishIngredientAvailabilityService::class)->syncForIngredientIds($createdIngredientIds);
        });
    }

    private function splitIngredientList(?string $ingredients): array
    {
        return collect(explode(',', (string) $ingredients))
            ->map(fn (string $name) => trim($name))
            ->filter()
            ->unique(fn (string $name) => Str::lower($name))
            ->values()
            ->all();
    }
}
