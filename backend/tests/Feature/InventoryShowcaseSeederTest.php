<?php
namespace Tests\Feature;

use App\Models\{Dish, Ingredient, IngredientStock, IngredientStockLot, IngredientStockTransaction, Order, User};
use App\Services\InventoryLedgerService;
use Database\Seeders\{BilingualRecipeIngredientSeeder, DemoMenuReadySeeder, InventoryShowcaseSeeder, RestaurantTablesSeeder, TieredDishPricingSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryShowcaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_menu_dishes_and_ingredients_have_costed_repeatable_inventory_scenarios(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-09 18:00:00', config('app.timezone')));
        DB::table('users')->insert(['user_id' => 1001, 'username' => 'seed-admin', 'email' => 'seed-admin@example.test', 'role' => 'admin']);
        User::factory()->create(['role' => 'kitchen']);
        User::factory()->create(['role' => 'staff', 'username' => 'DemoCourier']);
        User::factory()->create(['role' => 'user', 'username' => 'DemoCustomer05']);
        foreach (range(1, 8) as $id) DB::table('dish_types')->insert(['type_id' => $id, 'type_name' => 'Type '.$id, 'supports_tiered_portions' => $id !== 8]);
        DB::table('dishes')->insert(require database_path('seeders/DishCatalog.php'));
        $this->seed([RestaurantTablesSeeder::class, BilingualRecipeIngredientSeeder::class, TieredDishPricingSeeder::class]);
        \Illuminate\Support\Facades\Date::withTestNow(now()->copy()->startOfYear()->subDay(), fn () => $this->seed(DemoMenuReadySeeder::class));
        $queries = 0; $measuring = true;
        DB::listen(function ($query) use (&$queries, &$measuring) { if ($measuring) $queries++; });
        $started = microtime(true);
        $this->seed(InventoryShowcaseSeeder::class);
        $measuring = false;
        $seconds = microtime(true) - $started;
        fwrite(STDERR, sprintf("\nFull 30-dish year seed: %.2f seconds; %d SQL queries.\n", $seconds, $queries));
        $this->assertLessThan(500, $queries, 'Seeding should use bounded bulk queries, not one service call per ingredient.');
        $this->assertSame('2026-12-09 18:00:00', now()->format('Y-m-d H:i:s'));
        $this->assertSame(175, Order::count());
        $this->assertSame(30, DB::table('ingredient_reservation_allocations as a')->join('order_items as oi','oi.order_item_id','=','a.order_item_id')->where('a.status','active')->distinct()->count('oi.dish_id'));
        $this->assertSame(30, DB::table('ingredient_reservation_allocations as a')->join('order_items as oi','oi.order_item_id','=','a.order_item_id')->where('a.status','released')->distinct()->count('oi.dish_id'));
        $this->assertSame(60, DB::table('ingredient_reservation_allocations as a')->join('order_items as oi','oi.order_item_id','=','a.order_item_id')->join('orders as o','o.order_id','=','oi.order_id')->where('a.status','consumed')->select('oi.dish_id','o.order_type')->distinct()->get()->count());
        $this->assertSame(0, IngredientStockTransaction::whereNull('cost_per_stock_unit')->where('transaction_type','!=','inventory_reconciliation')->count());
        $this->assertSame(0, DB::table('ingredient_reservation_allocations')->whereNull('held_available_before')->count());
        $this->assertSame(0, DB::table('ingredient_reservation_allocations')->where('status','released')->whereNull('released_available_after')->count());
        $this->assertEquals(Ingredient::where('approval_status','approved')->count(), IngredientStock::count());
        $this->assertGreaterThan(0, IngredientStockTransaction::where('transaction_type','reversal')->count());
        $this->assertGreaterThan(0, IngredientStockTransaction::where('transaction_type','inventory_reconciliation')->count());
        foreach (IngredientStock::with('lots')->get() as $stock) $this->assertEquals($stock->quantity_left, $stock->lots->sum('quantity_remaining'));
        $this->actingAs(User::findOrFail(1001));
        $report = $this->getJson('/api/admin/stocks/reports')->assertOk()->json('data');
        foreach ($report as $row) {
            $this->assertNotNull($row['closing_value']);
            $this->assertTrue($row['reconciled']);
        }
        $this->getJson('/api/admin/stocks/reservations?by_dish=1&usage_type=consumed&dates=09%2F12%2F2026')->assertOk()->assertJsonPath('total', 30);
        // Seeded active allocations must remain usable by the real application ledger.
        $activeOrder = Order::findOrFail(DB::table('ingredient_stock_reservations')->where('status','active')->value('order_id'));
        \App\Models\Stock::consumeReservationForOrder($activeOrder, User::where('role','kitchen')->value('user_id'));
        $this->assertNotNull($activeOrder->fresh()->stock_deducted_at);
        $this->assertSame(0, DB::table('ingredient_stock_reservations')->where('order_id',$activeOrder->order_id)->where('status','active')->count());
        $before = [Order::count(), IngredientStockTransaction::count(), DB::table('stock_documents')->count()];
        $this->seed(InventoryShowcaseSeeder::class);
        $this->assertSame($before, [Order::count(), IngredientStockTransaction::count(), DB::table('stock_documents')->count()]);
        $this->travelBack();
    }

    public function test_repairing_cached_balance_does_not_change_reported_physical_stock(): void
    {
        $admin = User::factory()->create(['role'=>'admin']);
        $this->actingAs($admin);
        $ingredient = Ingredient::create(['ingredient_key'=>'cache-rice','ingredient_name'=>'Rice','ingredient_name_vi'=>'Gạo','quantity_unit'=>'g','approval_status'=>'approved','purchase_unit'=>'kg','purchase_to_stock_factor'=>1000]);
        $ledger = app(InventoryLedgerService::class);
        $entry = $ledger->receivePurchase($ingredient->ingredient_id, 1, 'kg', 20000, $admin->user_id);
        DB::table('ingredient_stocks')->where('ingredient_stock_id', $entry->ingredient_stock_id)->update(['quantity_left'=>1001]);
        $ledger->adjustToCount($ingredient->ingredient_id, 1000, 'g', 'Repair cache', $admin->user_id);
        $this->getJson('/api/admin/stocks/reports')->assertOk()->assertJsonPath('data.0.reconciled', true)->assertJsonPath('data.0.closing', '1000.000')->assertJsonPath('data.0.adjustments', '0.000')->assertJsonPath('data.0.closing_value', '20000.00');
    }

    public function test_counted_surplus_keeps_explicit_cost_and_does_not_guess_missing_cost(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $ingredient = Ingredient::create(['ingredient_key'=>'surplus-rice','ingredient_name'=>'Rice','ingredient_name_vi'=>'Gạo','quantity_unit'=>'g','approval_status'=>'approved','purchase_unit'=>'kg','purchase_to_stock_factor'=>1000]);
        $ledger = app(InventoryLedgerService::class);
        $ledger->receivePurchase($ingredient->ingredient_id, 1, 'kg', 20000, $admin->user_id);
        $this->postJson('/api/admin/stocks/ingredients/adjust', ['ingredient_id'=>$ingredient->ingredient_id,'counted_quantity'=>'1100','unit'=>'g','reason'=>'Known surplus','surplus_cost_per_stock_unit'=>'25.125'])->assertCreated();
        $movement = IngredientStockTransaction::where('transaction_type','inventory_adjustment')->firstOrFail();
        $this->assertSame('25.125000', $movement->cost_per_stock_unit);
        $this->assertSame('25.125000', $movement->lot->cost_per_stock_unit);
        $this->assertSame('2512.50', $movement->lot->purchase_cost);
        $ledger->adjustToCount($ingredient->ingredient_id, 1200, 'g', 'Unknown surplus', $admin->user_id);
        $this->assertNull(IngredientStockLot::orderByDesc('inventory_lot_id')->value('cost_per_stock_unit'));
        $this->assertNull($this->getJson('/api/admin/stocks/reports')->assertOk()->json('data.0.closing_value'));
        $this->withHeader('Accept-Language','vi')->postJson('/api/admin/stocks/ingredients/adjust', ['ingredient_id'=>$ingredient->ingredient_id,'counted_quantity'=>'1300','unit'=>'g','reason'=>'Invalid cost','surplus_cost_per_stock_unit'=>'-1'])->assertUnprocessable()->assertJsonPath('errors.surplus_cost_per_stock_unit.0', 'Giá trị tối thiểu là 0.');
        $this->withHeader('Accept-Language','en')->postJson('/api/admin/stocks/ingredients/adjust', ['ingredient_id'=>$ingredient->ingredient_id,'counted_quantity'=>'1300','unit'=>'g','reason'=>'Invalid cost','surplus_cost_per_stock_unit'=>'-1'])->assertUnprocessable()->assertJsonPath('errors.surplus_cost_per_stock_unit.0', 'The minimum value is 0.');
    }
}
