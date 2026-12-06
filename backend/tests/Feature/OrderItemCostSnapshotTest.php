<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\DishType;
use App\Models\Ingredient;
use App\Models\IngredientReservationAllocation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderItemCostSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_adapter_attributes_shared_ingredient_lots_and_immutable_cost_to_order_items(): void
    {
        $user = User::create(['username' => 'item-cost-user', 'email' => 'item-cost-user@example.test']);
        $order = Order::create(['order_id' => 'ITEM-COST-1', 'user_id' => $user->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $type = DishType::create(['type_name' => 'Item cost test', 'supports_tiered_portions' => false]);
        $firstDish = Dish::create(['dish_name' => 'First dish', 'image_url' => '00.jpg', 'type_id' => $type->type_id, 'is_active' => false]);
        $secondDish = Dish::create(['dish_name' => 'Second dish', 'image_url' => '00.jpg', 'type_id' => $type->type_id, 'is_active' => false]);
        $ingredient = Ingredient::create([
            'ingredient_key' => 'item-cost-flour', 'ingredient_name' => 'Test flour', 'ingredient_name_vi' => 'Bột thử',
            'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg',
            'purchase_to_stock_factor' => 1000, 'preparation_basis' => 'input_weight',
        ]);
        $ledger = app(\App\Services\InventoryLedgerService::class);
        $ledger->receivePurchase($ingredient->ingredient_id, 1, 'kg', 10000, null, 'LOW-COST', 'LOW-COST', '2027-01-01');
        $ledger->receivePurchase($ingredient->ingredient_id, 1, 'kg', 20000, null, 'HIGH-COST', 'HIGH-COST', '2027-01-15');

        $firstItem = OrderItem::create([
            'order_id' => $order->order_id, 'dish_id' => $firstDish->dish_id, 'quantity' => 1,
            'unit_price' => 500, 'ingredient_quantities_snapshot' => [[
                'ingredient_id' => $ingredient->ingredient_id, 'name' => 'Test flour', 'quantity' => 800, 'unit' => 'g',
            ]],
        ]);
        $secondItem = OrderItem::create([
            'order_id' => $order->order_id, 'dish_id' => $secondDish->dish_id, 'quantity' => 1,
            'unit_price' => 500, 'ingredient_quantities_snapshot' => [[
                'ingredient_id' => $ingredient->ingredient_id, 'name' => 'Test flour', 'quantity' => 500, 'unit' => 'g',
            ]],
        ]);

        \App\Models\Stock::reserveForOrder($order->fresh('items'), today()->toDateString());
        $allocationCount = IngredientReservationAllocation::count();
        $firstSnapshot = $firstItem->ingredientCostSnapshot();
        $secondSnapshot = $secondItem->ingredientCostSnapshot();

        $this->assertSame(8000.0, $firstSnapshot['total_cost']);
        $this->assertSame(8000.0, $secondSnapshot['total_cost']);
        $this->assertTrue($firstSnapshot['cost_complete']);
        $this->assertTrue($secondSnapshot['cost_complete']);
        $this->assertSame(800.0, (float) IngredientReservationAllocation::where('order_item_id', $firstItem->order_item_id)->sum('quantity'));
        $this->assertSame(500.0, (float) IngredientReservationAllocation::where('order_item_id', $secondItem->order_item_id)->sum('quantity'));

        // Repeated payment callbacks reuse the original held lots and item attribution.
        \App\Models\Stock::reserveForOrder($order->fresh('items'), today()->toDateString());
        $this->assertSame($allocationCount, IngredientReservationAllocation::count());
        $this->assertSame(8000.0, $firstItem->fresh()->ingredientCostSnapshot()['total_cost']);
        $this->assertSame(8000.0, $secondItem->fresh()->ingredientCostSnapshot()['total_cost']);

        \App\Models\Stock::consumeReservationForOrder($order, null);
        $this->assertSame(8000.0, $firstItem->fresh()->ingredientCostSnapshot()['consumed_total_cost']);
        $this->assertSame(8000.0, $secondItem->fresh()->ingredientCostSnapshot()['consumed_total_cost']);
        $this->assertSame(3, IngredientReservationAllocation::where('status', 'consumed')->count());
    }
}
