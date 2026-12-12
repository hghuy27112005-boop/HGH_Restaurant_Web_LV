<?php
namespace Tests\Feature;

use App\Models\{Dish, DishType, Ingredient, IngredientReservation, IngredientStock, Order, OrderItem, User};
use App\Services\InventoryLedgerService;
use Database\Seeders\Support\InventorySeedLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventorySeedLedgerParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_bulk_seed_matches_real_ledger_fefo_cost_and_reservation_snapshots(): void
    {
        $user=User::factory()->create(['role'=>'admin']);
        $type=DishType::create(['type_name'=>'Seed parity','supports_tiered_portions'=>false]);
        $dish=Dish::create(['dish_name'=>'Cơm','type_id'=>$type->type_id,'price'=>1000,'image_url'=>'00.jpg']);
        $results=[];
        foreach (['REF','BULK'] as $mode) {
            $ingredient=Ingredient::create(['ingredient_key'=>'parity-'.$mode,'ingredient_name'=>'Rice','ingredient_name_vi'=>'Gạo','approval_status'=>'approved','quantity_unit'=>'g','purchase_unit'=>'kg','purchase_to_stock_factor'=>1000]);
            $engine=$mode==='REF'?app(InventoryLedgerService::class):new InventorySeedLedger(collect([$ingredient]));
            $engine->receivePurchase($ingredient->ingredient_id,1,'kg',20000,$user->user_id,expiryDate:today()->addDays(20)->toDateString());
            $engine->receivePurchase($ingredient->ingredient_id,'.5','kg',15000,$user->user_id,expiryDate:today()->addDays(2)->toDateString());
            foreach (['REL','USE'] as $event) {
                $order=Order::create(['order_id'=>'PARITY-'.$mode.'-'.$event,'user_id'=>$user->user_id,'order_type'=>'delivery','subtotal_price'=>1000]);
                $item=OrderItem::create(['order_id'=>$order->order_id,'dish_id'=>$dish->dish_id,'quantity'=>1,'unit_price'=>1000]);
                $line=['ingredient_id'=>$ingredient->ingredient_id,'quantity'=>'600','unit'=>'g','order_item_id'=>$item->order_item_id];
                if ($mode==='REF') {
                    $engine->reserve($order->order_id,[$line],$user->user_id,today()->toDateString());
                    if ($event==='REL') $engine->release($order->order_id,'customer_cancellation_approved',$user->user_id);
                    else $engine->consume($order->order_id,$user->user_id);
                } else {
                    $engine->reserve($order->order_id,$item->order_item_id,[$line],1,$user->user_id,today()->toDateString());
                    $engine->finish($order->order_id,$event==='REL'?'released':'consumed',$user->user_id);
                }
            }
            if ($mode==='BULK') $engine->flush();
            $stock=IngredientStock::where('ingredient_id',$ingredient->ingredient_id)->firstOrFail();
            $results[$mode]=[
                'balance'=>$stock->quantity_left,
                'movements'=>DB::table('ingredient_stock_transactions')->where('ingredient_stock_id',$stock->ingredient_stock_id)->orderBy('ingredient_transaction_id')->get(['transaction_type','quantity','cost_per_stock_unit','quantity_before','quantity_after'])->map(fn($row)=>(array)$row)->all(),
                'allocations'=>DB::table('ingredient_reservation_allocations as a')->join('ingredient_stock_reservations as r','r.reservation_id','=','a.reservation_id')->where('r.ingredient_id',$ingredient->ingredient_id)->orderBy('allocation_id')->get(['a.quantity','a.status','a.cost_per_stock_unit_snapshot','a.held_available_before','a.held_available_after','a.released_available_before','a.released_available_after'])->map(fn($row)=>(array)$row)->all(),
                'documents'=>DB::table('stock_document_items')->where('ingredient_id',$ingredient->ingredient_id)->orderBy('id')->get(['unit','actual_quantity','stock_quantity','unit_price','amount'])->map(fn($row)=>(array)$row)->all(),
            ];
        }
        $this->assertSame('900.000',$results['BULK']['balance']);
        $this->assertSame($results['REF'],$results['BULK']);
    }
}
