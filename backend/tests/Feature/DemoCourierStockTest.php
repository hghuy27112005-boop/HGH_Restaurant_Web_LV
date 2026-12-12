<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Dish;
use App\Models\DishType;
use App\Models\Ingredient;
use App\Models\IngredientStockLot;
use App\Models\User;
use App\Services\InventoryLedgerService;
use App\Services\TieredRecipeService;
use Database\Seeders\DemoCourierSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoCourierStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_courier_demo_replenishes_exhausted_stock_through_explicit_demo_receipt_once(): void
    {
        User::factory()->create(['username' => 'admin', 'role' => 'admin']);
        User::factory()->create(['username' => 'DemoCourier', 'role' => 'staff']);
        User::factory()->create(['username' => 'DemoCustomer05', 'role' => 'user']);
        $type = DishType::create(['type_name' => 'Fixed', 'supports_tiered_portions' => false]);
        $dish = Dish::create(['dish_name' => 'Rice', 'dish_name_en' => 'Rice', 'image_url' => '', 'type_id' => $type->type_id, 'price' => 15000, 'is_active' => true]);
        $ingredient = Ingredient::create(['ingredient_key' => 'rice', 'ingredient_name' => 'Rice', 'ingredient_name_vi' => 'Gạo', 'stock_kind' => 'solid', 'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000, 'preparation_basis' => 'input_weight']);
        app(TieredRecipeService::class)->persistFixedPriceDish($dish, [$ingredient->ingredient_id], 15000, [$ingredient->ingredient_id => 100]);
        $ledger = app(InventoryLedgerService::class);
        $ledger->receivePurchase($ingredient->ingredient_id, 1, 'kg', 20000, null, expiryDate: today()->addMonth()->toDateString());
        $ledger->issue($ingredient->ingredient_id, 1000, 'g', 'internal_use', null);
        $this->seed(DemoCourierSeeder::class);
        $this->seed(DemoCourierSeeder::class);
        $this->assertSame(1, Bill::where('vnp_txn_ref', 'like', 'DEMO-COURIER-%')->count());
        $this->assertSame(2, IngredientStockLot::where('lot_type', 'purchase')->count());
        $this->assertDatabaseHas('ingredient_stock_transactions', ['transaction_type' => 'receipt', 'reason' => 'Demo-only replenishment for courier fixture / Nhập bổ sung minh họa cho đơn shipper demo, không phải mua hàng thật']);
    }
}
