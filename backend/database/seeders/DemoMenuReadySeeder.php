<?php

namespace Database\Seeders;

use App\Models\Dish;
use App\Models\DishRecipeVersion;
use App\Models\DishRecipeMeasurement;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Services\InventoryLedgerService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Deterministic, explicitly synthetic catalog and opening-stock data for demos.
 * No seed quantity or receipt in this class represents a real restaurant purchase.
 */
class DemoMenuReadySeeder extends Seeder
{
    private const LIQUID_TERMS = ['nước ', 'nước\t', 'nước-', 'dầu ', 'oil', 'sauce', 'sốt ', 'fish sauce', 'nước mắm', 'giấm', 'vinegar', 'syrup', 'broth', 'stock ', 'tương ', 'coconut milk', 'coconut water', 'milk', 'nước cốt dừa', 'nước hầm xương'];
    public function run(): void
    {
        DB::transaction(function (): void {
            $dishes = Dish::with(['ingredientRules.ingredient', 'recipeMeasurements', 'priceProfile'])->orderBy('dish_id')->get();
            if ($dishes->count() !== 30) {
                throw new RuntimeException('DemoMenuReadySeeder expects the 30 bilingual catalog dishes.');
            }
            $catalog = Ingredient::query()->get();
            $recipeIngredientIds = DB::table('dish_ingredient_rules')->distinct()->pluck('ingredient_id')->map(fn ($id) => (int) $id);
            $ingredients = Ingredient::query()->whereIn('ingredient_id', $recipeIngredientIds)->orderBy('ingredient_id')->get();
            if ($ingredients->isEmpty()) throw new RuntimeException('Seed the ingredient catalog before demo menu readiness.');

            $now = now();
            foreach ($ingredients as $ingredient) {
                $unit = $this->stockUnit($ingredient);
                $group = $this->quantityCategory($ingredient);
                $ingredient->forceFill([
                    'quantity_unit' => $unit,
                    'stock_kind' => $unit === 'ml' ? 'liquid' : 'solid',
                    'approval_status' => 'approved',
                    'purchase_unit' => $unit === 'ml' ? 'l' : 'kg',
                    'purchase_to_stock_factor' => 1000,
                    'preparation_basis' => 'input_weight',
                    'yield_percent' => null,
                    'quantity_category' => $group,
                    'quantity_step' => $unit === 'ml' ? 5 : 10,
                    'cost_per_unit' => $this->unitCost($ingredient, $unit),
                    'is_active' => true,
                    'created_at' => $ingredient->created_at ?: $now,
                    'updated_at' => $now,
                ])->save();
            }
            $normalizedIngredients = $ingredients->keyBy('ingredient_id');

            foreach ($dishes as $dish) {
                foreach ($dish->ingredientRules as $rule) {
                    // The dish rules were eager-loaded before catalog normalization;
                    // replace their cached relation so units/approval reflect the saved catalog.
                    $ingredient = $normalizedIngredients->get((int) $rule->ingredient_id);
                    if ($ingredient) $rule->setRelation('ingredient', $ingredient);
                    if (!$ingredient) throw new RuntimeException("Dish {$dish->dish_id} has a missing ingredient catalog row.");
                    $measurement = $dish->recipeMeasurements->firstWhere('ingredient_id', $rule->ingredient_id);
                    $unit = $ingredient->quantity_unit;
                    $preserve = $measurement
                        && $measurement->quantity_unit === $unit
                        && is_numeric($measurement->quantity_low) && (float) $measurement->quantity_low > 0
                        && is_numeric($measurement->quantity_standard) && (float) $measurement->quantity_standard > 0
                        && is_numeric($measurement->quantity_high) && (float) $measurement->quantity_high > 0
                        && (float) $measurement->quantity_low <= (float) $measurement->quantity_standard
                        && (float) $measurement->quantity_standard <= (float) $measurement->quantity_high
                        && ($measurement->is_variable || ((float) $measurement->quantity_low === (float) $measurement->quantity_standard
                            && (float) $measurement->quantity_standard === (float) $measurement->quantity_high));
                    if (!$measurement) $measurement = new DishRecipeMeasurement(['dish_id' => $dish->dish_id, 'ingredient_id' => $rule->ingredient_id]);
                    if (!$preserve) {
                        $standard = $this->demoServingAmount($ingredient, $rule->role, $unit);
                        $measurement->quantity_low = $standard;
                        $measurement->quantity_standard = $standard;
                        $measurement->quantity_high = $standard;
                        $measurement->is_variable = false;
                    }
                    $measurement->quantity_unit = $unit;
                    $measurement->minimum_quantity = $measurement->quantity_low;
                    $measurement->maximum_quantity = $measurement->quantity_high;
                    $measurement->save();
                }
            }

            // A demo receipt is a real ledger movement in the demo database, with
            // a visible reference and reason; balances are never written directly.
            $reference = 'DEMO-SEED-INITIAL';
            $receiptExists = DB::table('ingredient_stock_transactions')->where('reference_code', $reference)->where('transaction_type', 'receipt')->exists();
            if (!$receiptExists) {
                $inventory = app(InventoryLedgerService::class);
                foreach ($ingredients as $ingredient) {
                    $unit = $ingredient->purchase_unit;
                    $qty = 10.0; // 10 kg or 10 l for each demo catalog ingredient.
                    $cost = $this->demoPurchaseCost($ingredient);
                    $inventory->receivePurchase(
                        (int) $ingredient->ingredient_id,
                        $qty,
                        $unit,
                        $cost,
                        1001,
                        $reference,
                        'DEMO-INITIAL-' . $ingredient->ingredient_id,
                        $now->copy()->addMonths(6)->toDateString(),
                        'Seed receipt / Phiếu nhập seed'
                    );
                }
            }

            $availableByIngredient = app(InventoryLedgerService::class)->availableStockQuantities($ingredients->pluck('ingredient_id')->all());
            foreach ($dishes as $dish) {
                $rows = $dish->ingredientRules->map(function ($rule) use ($dish): array {
                    $measurement = $dish->recipeMeasurements->firstWhere('ingredient_id', $rule->ingredient_id);
                    $ingredient = $rule->ingredient;
                    return [
                        'ingredient_id' => (int) $ingredient->ingredient_id,
                        'name_vi' => $ingredient->ingredient_name_vi,
                        'name_en' => $ingredient->ingredient_name,
                        'role' => $rule->role,
                        'quantity_category' => $measurement->is_variable ? $ingredient->quantity_category : 'fixed',
                        'quantities' => [
                            'unit' => $measurement->quantity_unit,
                            'low' => (float) $measurement->quantity_low,
                            'standard' => (float) $measurement->quantity_standard,
                            'high' => (float) $measurement->quantity_high,
                            'is_variable' => (bool) $measurement->is_variable,
                        ],
                    ];
                })->values()->all();
                if (!trim((string) $dish->dish_name) || !trim((string) $dish->dish_name_en)
                    || !trim((string) $dish->ingredients) || !trim((string) $dish->ingredients_en)
                    || !trim((string) $dish->recipe_instructions) || !trim((string) $dish->recipe_instructions_en)
                    || $rows === [] || count($rows) > 40) {
                    throw new RuntimeException("Dish {$dish->dish_id} is missing bilingual publish content or has an invalid ingredient count.");
                }
                foreach ($rows as $row) {
                    $q = $row['quantities'];
                    if (empty($row['name_vi']) || empty($row['name_en']) || !in_array($q['unit'], ['g', 'ml'], true)
                        || $q['low'] <= 0 || $q['standard'] <= 0 || $q['high'] <= 0
                        || $q['low'] > $q['standard'] || $q['standard'] > $q['high']) {
                        throw new RuntimeException("Dish {$dish->dish_id} has an ingredient line that cannot be published.");
                    }
                }
                $profile = $dish->priceProfile;
                if (!$profile) throw new RuntimeException("Dish {$dish->dish_id} has no seed price profile.");
                $budgetService = app(\App\Services\DishRecipeBudget::class);
                // Keep seeded portions and catalog costs. Raise only to an existing price
                // group; preserve the margin where possible, never go below the allowed 5%.
                $fitted = null;
                foreach (\App\Services\TieredRecipeService::PRICE_GROUPS as $group => $prices) {
                    if ($prices['standard'] < $profile->price_standard) continue;
                    $margin = (float) $profile->minimum_gross_margin_percent;
                    $pricing = ['price_group'=>$group, 'prices'=>$prices, 'minimum_gross_margin_percent'=>$margin,
                        'tax_percent_included'=>(float) $profile->tax_percent_included, 'fixed_cost_per_serving'=>(float) $profile->fixed_cost_per_serving];
                    $report = $budgetService->evaluate($rows,$pricing);
                    if (collect($report['tiers'])->every(fn ($tier) => $tier['status'] === 'within')) { $fitted=$pricing; break; }
                }
                if (!$fitted) {
                    $prices = \App\Services\TieredRecipeService::PRICE_GROUPS['large'];
                    for ($margin = floor((float) $profile->minimum_gross_margin_percent); $margin >= 5; $margin--) {
                        $pricing = ['price_group'=>'large','prices'=>$prices,'minimum_gross_margin_percent'=>$margin,
                            'tax_percent_included'=>(float) $profile->tax_percent_included,'fixed_cost_per_serving'=>(float) $profile->fixed_cost_per_serving];
                        $report = $budgetService->evaluate($rows,$pricing);
                        if (collect($report['tiers'])->every(fn ($tier) => $tier['status'] === 'within')) { $fitted=$pricing; break; }
                    }
                }
                if (!$fitted) throw new RuntimeException("Dish {$dish->dish_id}: seed portions cannot fit any permitted price group.");
                $budgetService->assertAffordable($report,'vi');
                $profile->forceFill(['price_group'=>$fitted['price_group'], 'price_low'=>$fitted['prices']['low'],
                    'price_standard'=>$fitted['prices']['standard'], 'price_high'=>$fitted['prices']['high'],
                    'minimum_gross_margin_percent'=>$fitted['minimum_gross_margin_percent']])->save();
                $dish->forceFill(['price'=>$fitted['prices']['standard']])->save();
                $snapshot = [
                    'dish_name' => $dish->dish_name,
                    'dish_name_en' => $dish->dish_name_en,
                    'type_id' => (int) $dish->type_id,
                    'price' => (int) $dish->price,
                    'ingredients_text' => $dish->ingredients,
                    'ingredients_text_en' => $dish->ingredients_en,
                    'instructions' => $dish->recipe_instructions,
                    'instructions_en' => $dish->recipe_instructions_en,
                    'image_url' => $dish->getRawOriginal('image_url'),
                    'ingredients' => $rows,
                    'price_profile' => $profile ? [
                        'price_group' => $profile->price_group,
                        'prices' => ['low' => (int) $profile->price_low, 'standard' => (int) $profile->price_standard, 'high' => (int) $profile->price_high],
                        'minimum_gross_margin_percent' => (float) $profile->minimum_gross_margin_percent,
                        'tax_percent_included' => (float) $profile->tax_percent_included,
                        'fixed_cost_per_serving' => (float) $profile->fixed_cost_per_serving,
                    ] : null,
                    'seed_source' => 'demo_seed_baseline_estimates',
                ];
                $version = DishRecipeVersion::firstOrCreate(
                    ['dish_id' => $dish->dish_id, 'version' => 1],
                    ['status' => 'draft', 'snapshot' => $snapshot, 'created_by' => 1001, 'created_at' => $now, 'updated_at' => $now]
                );
                foreach ($rows as $row) {
                    $ingredientId = (int) $row['ingredient_id'];
                    $standard = (float) $row['quantities']['standard'];
                    if (($availableByIngredient[$ingredientId] ?? 0) + 0.0005 < $standard) {
                        throw new RuntimeException("Demo stock is insufficient to publish dish {$dish->dish_id}.");
                    }
                }
                if ($version->status === 'draft') {
                    $version->forceFill(['status' => 'published', 'published_by' => 1001, 'published_at' => $now, 'updated_at' => $now])->save();
                }
                $dish->forceFill(['is_active' => true])->save();
            }
        });

        $this->command?->info('Seeded 30 published demo dishes, approved g/ml ingredients and clearly labeled demo receipt lots.');
    }

    private function stockUnit(Ingredient $ingredient): string
    {
        $names = mb_strtolower(implode(' ', array_filter([
            $ingredient->ingredient_name_vi, $ingredient->ingredient_name, $ingredient->ingredient_key,
        ])));
        if (str_contains($names, 'water spinach')) return 'g';
        if (preg_match('/\bwater\b/u', $names)) return 'ml';
        foreach (self::LIQUID_TERMS as $term) if (str_contains($names, $term)) return 'ml';
        return 'g';
    }

    private function quantityCategory(Ingredient $ingredient): string
    {
        $known = ['protein', 'starch', 'mushroom', 'other'];
        if (in_array($ingredient->quantity_category, $known, true)) return $ingredient->quantity_category;
        return match (mb_strtolower((string) $ingredient->ingredient_group)) {
            'protein' => 'protein',
            'starch', 'noodles' => 'starch',
            'mushroom' => 'mushroom',
            default => 'other',
        };
    }

    private function demoServingAmount(Ingredient $ingredient, string $role, string $unit): float
    {
        $optional = $role === 'optional';
        $category = $this->quantityCategory($ingredient);
        if ($unit === 'ml') {
            $name = mb_strtolower((string) $ingredient->ingredient_name_vi . ' ' . (string) $ingredient->ingredient_name);
            if (!$optional && (str_contains($name, 'broth') || str_contains($name, 'stock') || str_contains($name, 'nước hầm') || str_contains($name, 'nước dùng'))) return 250;
            return $optional ? 10 : 15;
        }
        if ($optional) return match ($category) { 'protein' => 20, 'starch' => 20, 'mushroom' => 15, default => 10 };
        // Required fixed ingredients are usually accents, seasonings, or sides.
        // Giving every one a full protein/starch portion inflated seeded dish costs.
        if ($role === 'required_fixed') {
            return match ($category) { 'protein' => 15, 'starch' => 30, 'mushroom' => 8, default => 15 };
        }
        return match ($category) { 'protein' => 80, 'starch' => 100, 'mushroom' => 30, default => 35 };
    }

    private function unitCost(Ingredient $ingredient, string $unit): float
    {
        if ($ingredient->quantity_unit === $unit && is_numeric($ingredient->cost_per_unit) && (float) $ingredient->cost_per_unit > 0
            && !($ingredient->ingredient_key === 'instant noodles')) return (float) $ingredient->cost_per_unit;
        if (str_contains(mb_strtolower((string) $ingredient->ingredient_name), 'instant noodle')) return 51.25;
        return match ($this->quantityCategory($ingredient)) {
            'protein' => 120.0,
            'starch' => 30.0,
            'mushroom' => 90.0,
            default => $unit === 'ml' ? 25.0 : 45.0,
        };
    }

    private function demoPurchaseCost(Ingredient $ingredient): float
    {
        if (is_numeric($ingredient->cost_per_unit) && (float) $ingredient->cost_per_unit > 0) {
            // Seed 10 kg/l at the same per-g/ml estimate used by recipe costing.
            return (float) $ingredient->cost_per_unit * 1000 * 10;
        }
        return match ($this->quantityCategory($ingredient)) {
            'protein' => 1400000.0,
            'starch' => 450000.0,
            'mushroom' => 800000.0,
            default => $ingredient->quantity_unit === 'ml' ? 350000.0 : 300000.0,
        };
    }
}
