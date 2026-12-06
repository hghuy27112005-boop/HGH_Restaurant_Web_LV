<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\DishRecipeVersion;
use App\Models\User;
use App\Models\Stock;
use App\Services\InventoryLedgerService;
use App\Services\SellableDishService;
use Database\Seeders\BilingualRecipeIngredientSeeder;
use Database\Seeders\DemoMenuReadySeeder;
use Database\Seeders\TieredDishPricingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DemoMenuReadySeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_menu_seed_is_sellable_stocked_and_repeatable(): void
    {
        // Tests\TestCase rejects any database other than hgh_restaurant_test
        // before RefreshDatabase can run migrations.
        $this->seedDemoCatalogPrerequisites();
        $this->seed(BilingualRecipeIngredientSeeder::class);
        $this->seed(TieredDishPricingSeeder::class);
        $this->seed(DemoMenuReadySeeder::class);

        $dishIds = Dish::query()->orderBy('dish_id')->pluck('dish_id')->map(fn ($id) => (int) $id)->all();
        $this->assertCount(30, $dishIds);
        $this->assertSame(30, DishRecipeVersion::query()->where('status', 'published')->count());
        $this->assertSame(30, Dish::query()->where('is_active', true)->count());

        $recipeIngredientIds = DB::table('dish_ingredient_rules')->distinct()->pluck('ingredient_id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotEmpty($recipeIngredientIds);
        $this->assertSame(count($recipeIngredientIds), DB::table('ingredients')->whereIn('ingredient_id', $recipeIngredientIds)
            ->where('approval_status', 'approved')->whereIn('quantity_unit', ['g', 'ml'])->count());
        $this->assertSame(0, DB::table('dish_ingredient_rules as rules')
            ->leftJoin('dish_recipe_measurements as measurements', function ($join): void {
                $join->on('measurements.dish_id', '=', 'rules.dish_id')->on('measurements.ingredient_id', '=', 'rules.ingredient_id');
            })
            ->whereIn('rules.dish_id', $dishIds)
            ->where(function ($query): void {
                $query->whereNull('measurements.ingredient_id')->orWhereNotIn('measurements.quantity_unit', ['g', 'ml'])
                    ->orWhere('measurements.quantity_standard', '<=', 0);
            })->count());

        $ingredientStocks = DB::table('ingredient_stocks')->whereIn('ingredient_id', $recipeIngredientIds)->get()->keyBy('ingredient_id');
        $this->assertCount(count($recipeIngredientIds), $ingredientStocks);
        $this->assertGreaterThanOrEqual(count($recipeIngredientIds), DB::table('ingredient_stock_lots')
            ->whereIn('ingredient_stock_id', $ingredientStocks->pluck('ingredient_stock_id'))->count());
        $this->assertSame(count($recipeIngredientIds), DB::table('ingredient_stock_transactions')
            ->where('transaction_type', 'receipt')->where('reference_code', 'DEMO-SEED-INITIAL')
            ->whereIn('ingredient_stock_id', $ingredientStocks->pluck('ingredient_stock_id'))->distinct('ingredient_stock_id')->count('ingredient_stock_id'));

        $availability = app(SellableDishService::class)->availabilityByDishIds($dishIds);
        $this->assertCount(30, $availability);
        $this->assertSame([], array_keys(array_filter($availability, fn ($canOrder) => !$canOrder)));
        foreach ($dishIds as $dishId) {
            $dish = Dish::with('ingredientRules')->findOrFail($dishId);
            foreach ($dish->ingredientRules as $rule) {
                $measurement = DB::table('dish_recipe_measurements')->where('dish_id', $dishId)->where('ingredient_id', $rule->ingredient_id)->first();
                $this->assertGreaterThanOrEqual((float) $measurement->quantity_standard,
                    app(InventoryLedgerService::class)->availableStockQuantity((int) $rule->ingredient_id),
                    "Seeded stock must cover dish {$dishId}, ingredient {$rule->ingredient_id}.");
            }
        }

        $menu = $this->getJson('/api/dishes')->assertOk()->json();
        $this->assertCount(30, $menu);
        $this->assertTrue(collect($menu)->every(fn ($dish) => (bool) ($dish['can_order'] ?? false)));

        $customer = User::create(['username' => 'seed-check-customer', 'email' => 'seed-check-customer@example.test', 'role' => 'user']);
        Sanctum::actingAs($customer);
        $this->postJson('/api/cart/check-ingredients', ['items' => [['dish_id' => $dishIds[0], 'quantity' => 1]]])->assertOk()->assertJsonPath('ok', true);
        $priced = app(\App\Services\TieredRecipeService::class)->orderPricingSnapshot(Dish::findOrFail($dishIds[0]), 'standard', null, (int) $customer->user_id);
        $this->assertNull(Stock::checkAvailability([['ingredient_quantities_snapshot' => $priced['ingredient_quantities'], 'quantity' => 1]], now()->toDateString(), true));

        $before = [
            'versions' => DB::table('dish_recipe_versions')->count(),
            'lots' => DB::table('ingredient_stock_lots')->count(),
            'receipts' => DB::table('ingredient_stock_transactions')->where('transaction_type', 'receipt')->where('reference_code', 'DEMO-SEED-INITIAL')->count(),
            'stock' => DB::table('ingredient_stocks')->orderBy('ingredient_id')->pluck('quantity_left')->all(),
            'lot_balances' => DB::table('ingredient_stock_lots')->orderBy('inventory_lot_id')->pluck('quantity_remaining')->all(),
        ];
        $this->seed(DemoMenuReadySeeder::class);
        $after = [
            'versions' => DB::table('dish_recipe_versions')->count(),
            'lots' => DB::table('ingredient_stock_lots')->count(),
            'receipts' => DB::table('ingredient_stock_transactions')->where('transaction_type', 'receipt')->where('reference_code', 'DEMO-SEED-INITIAL')->count(),
            'stock' => DB::table('ingredient_stocks')->orderBy('ingredient_id')->pluck('quantity_left')->all(),
            'lot_balances' => DB::table('ingredient_stock_lots')->orderBy('inventory_lot_id')->pluck('quantity_remaining')->all(),
        ];
        $this->assertSame($before, $after, 'Rerunning the demo readiness seeder must not duplicate receipts, lots, or recipe versions.');

        fwrite(STDOUT, json_encode([
            'dishes' => count($dishIds), 'published_versions' => $before['versions'],
            'recipe_ingredients' => count($recipeIngredientIds), 'receipt_lots' => $before['lots'],
            'seed_receipts' => $before['receipts'], 'all_sellable' => true, 'cart_validation' => 'passed',
            'repeat_seed' => 'idempotent',
        ], JSON_UNESCAPED_SLASHES) . PHP_EOL);
    }

    private function seedDemoCatalogPrerequisites(): void
    {
        DB::table('users')->insert([
            'user_id' => 1001, 'username' => 'seed-admin', 'email' => 'seed-admin@example.test',
            'role' => 'admin', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('dish_types')->insert([
            ['type_id' => 1, 'type_name' => 'Rice and cakes', 'supports_tiered_portions' => true],
            ['type_id' => 2, 'type_name' => 'Stir-fried and savory', 'supports_tiered_portions' => true],
            ['type_id' => 3, 'type_name' => 'Noodles', 'supports_tiered_portions' => true],
            ['type_id' => 4, 'type_name' => 'Soup', 'supports_tiered_portions' => true],
            ['type_id' => 5, 'type_name' => 'Stew and hotpot', 'supports_tiered_portions' => true],
            ['type_id' => 6, 'type_name' => 'Fried', 'supports_tiered_portions' => true],
            ['type_id' => 7, 'type_name' => 'Salads and vegetables', 'supports_tiered_portions' => true],
            ['type_id' => 8, 'type_name' => 'Drinks and desserts', 'supports_tiered_portions' => false],
        ]);
        DB::table('dishes')->insert(require database_path('seeders/DishCatalog.php'));
    }
}
