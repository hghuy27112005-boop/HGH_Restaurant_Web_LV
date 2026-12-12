<?php
namespace Tests\Feature;

use App\Models\{Ingredient, User};
use App\Services\InventoryLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Tests\TestCase;

class InventoryReportDatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_disjoint_dates_only_count_selected_flows_and_keep_true_boundary_balances(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        $ingredient = Ingredient::create(['ingredient_key'=>'report-days','ingredient_name'=>'Rice','ingredient_name_vi'=>'Gạo','approval_status'=>'approved','quantity_unit'=>'g','purchase_unit'=>'kg','purchase_to_stock_factor'=>1000]);
        $ledger = app(InventoryLedgerService::class);
        foreach ([7,8,9,10] as $day) Date::withTestNow('2026-12-'.$day.' 12:00:00', fn () => $ledger->receivePurchase($ingredient->ingredient_id, 1, 'kg', 10000, null));
        $response = $this->getJson('/api/admin/stocks/reports?'.http_build_query(['calendar'=>1, 'dates'=>'10/12/2026,08/12/2026']))->assertOk()
            ->assertJsonPath('data.0.opening','1000.000')->assertJsonPath('data.0.receipts','2000.000')->assertJsonPath('data.0.closing','4000.000')
            ->assertJsonPath('data.0.unselected_change','1000.000')->assertJsonPath('data.0.closing_value','40000.00')
            ->assertJsonPath('selected_dates',['2026-12-08','2026-12-10']);
        $this->assertSame(['2026-12-08','2026-12-10'], array_column($response->json('data.0.days'),'date'));
        $this->getJson('/api/admin/stocks/reports?dates=31%2F02%2F2026')->assertUnprocessable();
        $this->getJson('/api/admin/stocks/reports?dates=09%2F12%2F2026')->assertOk()->assertJsonPath('data.0.opening','2000.000')->assertJsonPath('data.0.receipts','1000.000')->assertJsonPath('data.0.closing','3000.000')->assertJsonPath('data.0.unselected_change','0.000');
    }

    public function test_dish_usage_excludes_unselected_days_and_clear_calendar_includes_history(): void
    {
        $user = User::factory()->create(['role'=>'admin']);
        $this->actingAs($user);
        $ingredient = Ingredient::create(['ingredient_key'=>'report-cooking-days','ingredient_name'=>'Rice','ingredient_name_vi'=>'Gạo','approval_status'=>'approved','quantity_unit'=>'g','purchase_unit'=>'kg','purchase_to_stock_factor'=>1000]);
        $ledger = app(InventoryLedgerService::class);
        $type = \App\Models\DishType::create(['type_name'=>'Report recipe','supports_tiered_portions'=>false]);
        $dish = \App\Models\Dish::create(['dish_name'=>'Cơm','dish_name_en'=>'Rice dish','type_id'=>$type->type_id,'price'=>1000,'image_url'=>'00.jpg']);
        foreach ([8,9,10] as $day) Date::withTestNow('2026-12-'.$day.' 12:00:00', function () use ($ledger,$ingredient,$dish,$user,$day) {
            $ledger->receivePurchase($ingredient->ingredient_id,1,'kg',10000,null);
            $order = \App\Models\Order::create(['order_id'=>'REPORT-'.$day,'user_id'=>$user->user_id,'order_type'=>'delivery','subtotal_price'=>1000]);
            $item = \App\Models\OrderItem::create(['order_id'=>$order->order_id,'dish_id'=>$dish->dish_id,'quantity'=>1,'unit_price'=>1000]);
            $ledger->reserve($order->order_id,[['ingredient_id'=>$ingredient->ingredient_id,'quantity'=>100,'unit'=>'g','order_item_id'=>$item->order_item_id]]);
            $ledger->consume($order->order_id);
        });
        $this->getJson('/api/admin/stocks/reports?'.http_build_query(['dates'=>'08/12/2026,10/12/2026']))->assertOk()->assertJsonPath('data.0.consumption','200.000')->assertJsonPath('dish_usage.0.quantity','200.000');
        Date::withTestNow('2026-12-11 12:00:00', function () {
            $this->getJson('/api/admin/stocks/reports?calendar=1')->assertOk()->assertJsonPath('from','2026-12-08')->assertJsonPath('dish_usage.0.quantity','300.000');
        });
    }
}
