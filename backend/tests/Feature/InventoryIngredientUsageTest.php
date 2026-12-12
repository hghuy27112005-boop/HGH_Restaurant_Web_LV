<?php
namespace Tests\Feature;

use App\Models\{Ingredient, IngredientReservationAllocation, Order, OrderItem, Dish, User};
use App\Services\InventoryLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryIngredientUsageTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $id = 'USAGE', int $dishCount = 2): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = Ingredient::create(['ingredient_key' => 'usage-rice-'.$id, 'ingredient_name' => 'Rice', 'ingredient_name_vi' => 'Gạo', 'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000, 'preparation_basis' => 'input_weight']);
        $ledger = app(InventoryLedgerService::class);
        $ledger->receivePurchase($ingredient->ingredient_id, '.1', 'kg', 1000, null);
        $ledger->receivePurchase($ingredient->ingredient_id, '1', 'kg', 20000, null);
        $order = Order::create(['order_id' => $id, 'user_id' => $user->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $type = DB::table('dish_types')->insertGetId(['type_name' => 'Usage '.$id], 'type_id');
        $requirements = [];
        if ($dishCount > 2) $ledger->receivePurchase($ingredient->ingredient_id, '10', 'kg', 200000, null);
        foreach (range(1, $dishCount) as $index) {
            $name = 'Cơm '.$index;
            $dish = Dish::create(['type_id' => $type, 'dish_name' => $name, 'dish_name_en' => 'Rice dish', 'price' => 1000, 'image_url' => '00.jpg']);
            $item = OrderItem::create(['order_id' => $order->order_id, 'dish_id' => $dish->dish_id, 'quantity' => 2, 'unit_price' => 1000]);
            $requirements[] = ['ingredient_id' => $ingredient->ingredient_id, 'quantity' => 150, 'unit' => 'g', 'order_item_id' => $item->order_item_id];
        }
        $ledger->reserve($order->order_id, $requirements);
        return [$order, $ingredient, $ledger];
    }

    private function usage(string $type): array
    {
        return $this->getJson('/api/admin/stocks/reservations?by_dish=1&usage_type='.$type)->assertOk()->assertJsonPath('total', 2)->json('data');
    }

    public function test_reserve_and_release_capture_sequential_availability_per_dish_across_lots(): void
    {
        [$order, $ingredient, $ledger] = $this->fixture();
        $held = collect($this->usage('held'))->sortBy('order_item_id')->values();
        $this->assertSame('1100.000', $held[0]['ingredients'][0]['before']);
        $this->assertSame('950.000', $held[0]['ingredients'][0]['after']);
        $this->assertSame('950.000', $held[1]['ingredients'][0]['before']);
        $this->assertSame('800.000', $held[1]['ingredients'][0]['after']);
        $this->assertSame('150.000', $held[0]['ingredients'][0]['quantity']);
        $this->assertCount(2, $held[0]['ingredients'][0]['lots']);
        $this->getJson('/api/admin/stocks/reservations?by_dish=1')->assertOk()->assertJsonPath('total', 0);
        $ledger->release($order->order_id, 'customer_cancelled');
        $released = collect($this->usage('released'))->sortBy('order_item_id')->values();
        $this->assertSame('800.000', $released[0]['ingredients'][0]['before']);
        $this->assertSame('950.000', $released[0]['ingredients'][0]['after']);
        $this->assertSame('1100.000', $released[1]['ingredients'][0]['after']);
        $this->assertEquals(1100, $ledger->availableStockQuantity($ingredient->ingredient_id));
        $this->usage('held'); // A hold remains in history after release.
    }

    public function test_consumption_uses_recorded_movements_not_the_current_recipe_or_balance(): void
    {
        [$order, $ingredient, $ledger] = $this->fixture();
        $ledger->consume($order->order_id);
        $ledger->receivePurchase($ingredient->ingredient_id, '2', 'kg', 40000, null);
        $order->items()->update(['ingredient_quantities_snapshot' => json_encode([])]);
        $used = collect($this->usage('consumed'))->sortBy('order_item_id')->values();
        $this->assertSame('1100.000', $used[0]['ingredients'][0]['before']);
        $this->assertSame('950.000', $used[0]['ingredients'][0]['after']);
        $this->assertSame('800.000', $used[1]['ingredients'][0]['after']);
        $this->assertSame('150.000', $used[0]['ingredients'][0]['quantity']);
        $this->assertSame(2, $used[0]['servings']);
        $this->getJson('/api/admin/stocks/reservations?by_dish=1&usage_type=released')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_old_missing_snapshots_stay_unknown_and_invalid_type_is_rejected(): void
    {
        $this->fixture();
        DB::table('ingredient_reservation_allocations')->update(['held_available_before' => null, 'held_available_after' => null]);
        foreach ($this->usage('held') as $group) {
            $this->assertNull($group['ingredients'][0]['before']);
            $this->assertNull($group['ingredients'][0]['after']);
            $this->assertSame('150.000', $group['ingredients'][0]['quantity']);
        }
        $this->getJson('/api/admin/stocks/reservations?by_dish=1&usage_type=invalid')->assertUnprocessable();
    }

    public function test_pagination_counts_dishes_and_keeps_all_columns_in_each_table(): void
    {
        $this->fixture('USAGE-PAGE', 26);
        $this->getJson('/api/admin/stocks/reservations?by_dish=1&usage_type=held')->assertOk()->assertJsonPath('total', 26)->assertJsonPath('last_page', 2)->assertJsonCount(25, 'data');
        $this->getJson('/api/admin/stocks/reservations?by_dish=1&usage_type=held&page=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(1, 'data.0.ingredients')->assertJsonCount(2, 'data.0.ingredients.0.lots');
    }

    public function test_releasing_expired_allocations_does_not_invent_available_stock(): void
    {
        [$order, , $ledger] = $this->fixture();
        DB::table('ingredient_stock_lots')->where('quantity_received', 100)->update(['expiry_date' => today()->subDay()->toDateString()]);
        $ledger->release($order->order_id, 'customer_cancelled');
        $released = collect($this->usage('released'))->sortBy('order_item_id')->values();
        $this->assertSame('800.000', $released[0]['ingredients'][0]['before']);
        $this->assertSame('850.000', $released[0]['ingredients'][0]['after']);
        $this->assertSame('150.000', $released[0]['ingredients'][0]['quantity']);
        $this->assertSame('1000.000', $released[1]['ingredients'][0]['after']);
    }

    public function test_filter_matches_the_selected_event_date_and_paginates_dishes(): void
    {
        [$order, , $ledger] = $this->fixture();
        DB::table('ingredient_reservation_allocations')->update(['created_at' => '2026-12-08 12:00:00']);
        $ledger->release($order->order_id, 'customer_cancelled');
        DB::table('ingredient_reservation_allocations')->update(['released_at' => '2026-12-10 12:00:00']);
        $url = '/api/admin/stocks/reservations?by_dish=1&';
        $this->getJson($url.http_build_query(['usage_type' => 'held', 'dates' => '08/12/2026']))->assertOk()->assertJsonPath('total', 2);
        $this->getJson($url.http_build_query(['usage_type' => 'released', 'dates' => '08/12/2026']))->assertOk()->assertJsonPath('total', 0);
        $this->getJson($url.http_build_query(['usage_type' => 'released', 'dates' => '10/12/2026']))->assertOk()->assertJsonPath('total', 2);
    }
}
