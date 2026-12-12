<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\IngredientReservation;
use App\Models\Order;
use App\Models\User;
use App\Services\InventoryLedgerService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryHistoryFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_nonconsecutive_calendar_dates_filter_movements_without_including_days_between(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $ingredient = Ingredient::create(['ingredient_key' => 'history-rice', 'ingredient_name' => 'Rice', 'ingredient_name_vi' => 'Gạo', 'stock_kind' => 'solid', 'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => '1000']);
        foreach ([8, 9, 10] as $day) {
            $this->travelTo(Carbon::create(2026, 12, $day, 14, 0, 0, 'Asia/Ho_Chi_Minh'));
            $entry = app(InventoryLedgerService::class)->receivePurchase($ingredient->ingredient_id, '1', 'kg', '100000', null, expiryDate: '2027-01-01');
            // The immutable ledger uses a database default timestamp; set historical test fixtures explicitly.
            DB::table('ingredient_stock_transactions')->where('ingredient_transaction_id', $entry->ingredient_transaction_id)->update(['created_at' => now()]);
        }
        $response = $this->getJson('/api/admin/stocks/ingredients/history?'.http_build_query(['dates' => '08/12/2026,10/12/2026']))->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('last_page', 1);
        $this->assertStringStartsWith('10/12/2026', $response->json('data.0.created_at_display'));
        $this->getJson('/api/admin/stocks/ingredients/history?'.http_build_query(['grouped' => 1, 'dates' => '08/12/2026,10/12/2026']))
            ->assertOk()->assertJsonPath('total', 2)->assertJsonCount(2, 'data');
        $this->getJson('/api/admin/stocks/ingredients/history')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/admin/stocks/ingredients/history?'.http_build_query(['dates' => '31/02/2026']))->assertUnprocessable();
        $this->travelBack();
    }

    public function test_reservation_dates_match_creation_release_or_consumption_and_return_real_pagination(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = Ingredient::create(['ingredient_key' => 'history-water', 'ingredient_name' => 'Water', 'ingredient_name_vi' => 'Nước']);
        $order = Order::create(['order_id' => 'HISTORY-ORDER', 'user_id' => $user->user_id, 'order_type' => 'delivery', 'total_amount' => 0, 'payment_status' => 'unpaid']);
        $this->travelTo(Carbon::parse('2026-12-08 14:00:00', 'Asia/Ho_Chi_Minh'));
        for ($i = 0; $i < 51; $i++) {
            IngredientReservation::create(['order_id' => $order->order_id, 'ingredient_id' => $ingredient->ingredient_id, 'unit_code' => 'ml', 'quantity' => '1', 'status' => 'released', 'released_at' => Carbon::parse('2026-12-10 15:00:00', 'Asia/Ho_Chi_Minh')]);
        }
        $url = '/api/admin/stocks/reservations?';
        $this->getJson($url.http_build_query(['dates' => '10/12/2026']))->assertOk()->assertJsonPath('total', 51)->assertJsonPath('last_page', 2)->assertJsonCount(50, 'data')->assertJsonPath('data.0.name_vi', 'Nước');
        $this->getJson($url.http_build_query(['dates' => '10/12/2026', 'page' => 2]))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($url.http_build_query(['dates' => '09/12/2026']))->assertOk()->assertJsonPath('total', 0);
        $this->getJson($url.http_build_query(['dates' => '08/12/2026']))->assertOk()->assertJsonPath('total', 51);
        $this->travelBack();
    }
}
