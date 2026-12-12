<?php
namespace Tests\Feature;

use App\Models\{Ingredient, User, DishType, Dish, Order, OrderItem};
use App\Services\InventoryLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryDishReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_summary_counts_items_once_and_preserves_filters_and_missing_costs(): void
    {
        $admin = User::factory()->create(['role'=>'admin']);
        $this->actingAs($admin);
        Date::withTestNow('2026-12-09 12:00:00', function () use ($admin) {
            $ledger = app(InventoryLedgerService::class);
            $ingredients = [];
            foreach (['Rice','Salt'] as $name) {
                $i = Ingredient::create(['ingredient_key'=>$name,'ingredient_name'=>$name,'ingredient_name_vi'=>$name,'approval_status'=>'approved','quantity_unit'=>'g','purchase_unit'=>'kg','purchase_to_stock_factor'=>1000]);
                $ledger->receivePurchase($i->ingredient_id,'.1','kg',1000,null,expiryDate:'2026-12-10');
                $ledger->receivePurchase($i->ingredient_id,1,'kg',20000,null,expiryDate:'2026-12-20');
                $ingredients[] = $i;
            }
            $type = DishType::create(['type_name'=>'Report','supports_tiered_portions'=>false]);
            $dish = Dish::create(['dish_name'=>'Cơm','dish_name_en'=>'Rice dish','type_id'=>$type->type_id,'price'=>1000,'image_url'=>'00.jpg']);
            foreach (['delivery'=>2,'booking_table'=>3] as $channel=>$quantity) {
                $order = Order::create(['order_id'=>'R-'.$channel,'user_id'=>$admin->user_id,'order_type'=>$channel,'subtotal_price'=>1000]);
                $item = OrderItem::create(['order_id'=>$order->order_id,'dish_id'=>$dish->dish_id,'quantity'=>$quantity,'unit_price'=>1000]);
                $ledger->reserve($order->order_id,array_map(fn ($i)=>['ingredient_id'=>$i->ingredient_id,'quantity'=>200,'unit'=>'g','order_item_id'=>$item->order_item_id],$ingredients));
                $ledger->consume($order->order_id);
            }
            $url = '/api/admin/stocks/reports/dishes';
            // Match the query string used by the browser, including an inactive filter.
            $this->getJson($url.'?calendar=1&ingredient_filter=0')->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.servings',5)->assertJsonPath('data.0.cost_total','14000.00');
            $this->getJson($url.'?calendar=1&channel=delivery')->assertOk()->assertJsonPath('data.0.servings',2)->assertJsonPath('data.0.cost_total','6000.00');
            $filter = http_build_query(['calendar'=>1,'ingredient_filter'=>1,'ingredient_ids'=>[$ingredients[0]->ingredient_id]]);
            $this->getJson($url.'?'.$filter)->assertOk()->assertJsonPath('data.0.servings',5)->assertJsonPath('data.0.cost_total','7000.00');
            $this->getJson($url.'/'.$dish->dish_id.'?'.$filter)->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.quantity','400.000')->assertJsonPath('data.0.cost_total','7000.00');
            $this->getJson($url.'?calendar=1&ingredient_filter=1')->assertOk()->assertJsonPath('total',0);
            $this->getJson($url.'?dates=08%2F12%2F2026')->assertOk()->assertJsonPath('total',0);
            DB::table('ingredient_stock_transactions')->where('transaction_type','consumption')->update(['cost_per_stock_unit'=>null]);
            $this->getJson($url.'?calendar=1')->assertOk()->assertJsonPath('data.0.cost_total',null);
            $this->getJson($url.'/'.$dish->dish_id.'?calendar=1')->assertOk()->assertJsonPath('data.0.cost_total',null);
        });
        $this->actingAs(User::factory()->create(['role'=>'user']));
        $this->getJson('/api/admin/stocks/reports/dishes')->assertForbidden();
    }
}
