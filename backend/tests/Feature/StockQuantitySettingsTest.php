<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\DishType;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Stock;
use App\Models\User;
use App\Services\TieredRecipeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockQuantitySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_cart_does_not_apply_a_synthetic_gram_cap_but_keeps_serving_limits(): void
    {
        $user = User::create(['username' => 'gram-limit', 'email' => 'gram-limit@example.test']);
        Sanctum::actingAs($user);
        $type = DishType::create(['type_name' => 'Fixed price', 'supports_tiered_portions' => false]);
        $dish = Dish::create(['dish_name' => 'Soup', 'image_url' => '00.jpg', 'type_id' => $type->type_id]);
        $ingredient = Ingredient::create([
            'ingredient_key' => 'glass noodles', 'ingredient_name_vi' => 'Miến',
            'quantity_category' => 'starch', 'quantity_unit' => 'g', 'approval_status' => 'approved',
        ]);
        app(TieredRecipeService::class)->persistFixedPriceDish($dish, [$ingredient->ingredient_id], 15000, [$ingredient->ingredient_id => 250]);
        \App\Models\DishRecipeVersion::create([
            'dish_id' => $dish->dish_id, 'version' => 1, 'status' => 'published',
            'snapshot' => ['ingredients' => [[
                'ingredient_id' => $ingredient->ingredient_id,
                'quantities' => ['unit' => 'g', 'standard' => 250],
            ]]],
        ]);

        $this->postJson('/api/cart/check-ingredients', ['items' => [
            ['dish_id' => $dish->dish_id, 'quantity' => 4],
        ]])->assertOk();
        $this->postJson('/api/cart/check-ingredients', ['items' => [
            ['dish_id' => $dish->dish_id, 'quantity' => 3],
            ['dish_id' => $dish->dish_id, 'quantity' => 2],
        ]])->assertOk();

        $this->postJson('/api/cart/check-ingredients', ['items' => [
            ['dish_id' => $dish->dish_id, 'quantity' => 51],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');
        $this->postJson('/api/cart/check-ingredients', ['items' => [
            ['dish_id' => $dish->dish_id, 'quantity' => 30],
            ['dish_id' => $dish->dish_id, 'quantity' => 21, 'price_tier' => 'standard'],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items');
    }

    public function test_availability_is_read_only_and_respects_active_reservations(): void
    {
        $ingredient = Ingredient::create([
            'ingredient_key' => 'glass noodles', 'ingredient_name' => 'Glass noodles', 'ingredient_name_vi' => 'Miến',
            'quantity_category' => 'starch', 'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000,
        ]);
        $type = DishType::create(['type_name' => 'Test dishes']);
        $first = Dish::create(['dish_name' => 'First dish', 'image_url' => '00.jpg', 'type_id' => $type->type_id]);
        $second = Dish::create(['dish_name' => 'Second dish', 'image_url' => '00.jpg', 'type_id' => $type->type_id]);
        $date = now()->toDateString();
        $items = array_map(fn (Dish $dish) => [
            'dish_id' => $dish->dish_id, 'quantity' => 2,
            'ingredient_quantities_snapshot' => [[
                'ingredient_id' => $ingredient->ingredient_id, 'name' => 'Miến', 'unit' => 'g', 'quantity' => 250,
            ]],
        ], [$first, $second]);

        $this->assertSame([], Stock::orderLimitIssues($items));
        $blocked = Stock::checkAvailability($items, $date, true);
        $this->assertSame('insufficient', $blocked['status']);
        $this->assertSame(0, IngredientStock::count(), 'Read-only check must not create a default balance row.');
        app(\App\Services\InventoryLedgerService::class)->receivePurchase($ingredient->ingredient_id, 1.1, 'kg', 11000, null);
        $stock = IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->firstOrFail();
        $this->assertNull(Stock::checkAvailability($items, $date, true));
        $stock->refresh()->update(['quantity_left' => 1100]);
        $user = User::create(['username' => 'reservation-user', 'email' => 'reservation@example.test']);
        Order::create([
            'order_id' => '202601150001', 'order_stt' => '001', 'user_id' => $user->user_id,
            'order_type' => 'delivery', 'subtotal_price' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        \App\Models\IngredientReservation::create([
            'order_id' => '202601150001', 'ingredient_id' => $ingredient->ingredient_id,
            'unit_code' => 'g', 'quantity' => 100, 'status' => 'active',
        ]);
        $items[1]['ingredient_quantities_snapshot'][0]['quantity'] = 251;
        $shortage = Stock::checkAvailability($items, $date, true);
        $this->assertSame('insufficient', $shortage['status']);
        $this->assertSame(1000.0, $shortage['out_of_stock'][0]['available']);
        request()->headers->set('Accept-Language', 'en');
        $this->assertSame('Glass noodles', Stock::shortagePayload($shortage)['out_of_stock'][0]['ingredient_name']);
    }

    public function test_shared_stock_settings_are_reused_for_fixed_amounts_and_fixed_price_dishes(): void
    {
        $service = app(TieredRecipeService::class);
        $ingredient = Ingredient::create([
            'ingredient_key' => 'glass noodles', 'ingredient_name_vi' => 'Miến',
            'quantity_category' => 'protein', 'quantity_unit' => 'g', 'cost_per_unit' => 1, 'quantity_step' => 10,
            'approval_status' => 'approved',
        ]);
        $id = $ingredient->ingredient_id;
        $tieredType = DishType::create(['type_name' => 'Tiered', 'supports_tiered_portions' => true]);
        $dish = Dish::create(['dish_name' => 'Noodle soup', 'image_url' => '00.jpg', 'type_id' => $tieredType->type_id]);
        $dish->ingredientRules()->create(['ingredient_id' => $id, 'role' => 'optional']);
        $prices = TieredRecipeService::PRICE_GROUPS['medium'];
        $pricing = ['price_group' => 'medium', 'prices' => $prices, 'minimum_gross_margin_percent' => 10, 'tax_percent_included' => 0, 'fixed_cost_per_serving' => 0];
        $input = ['pricing' => $pricing, 'quantities' => [[
            'ingredient_id' => $id, 'category' => 'protein', 'unit' => 'unit', 'cost_per_unit' => 1, 'step' => 10,
            'minimum_quantity' => 10, 'maximum_quantity' => 30,
        ]]];

        $validated = $service->validateAndNormalize($input, [$id]);
        $settings = $validated['quantities'][$id];
        $this->assertSame(['protein', 'g', 1.0, 10.0], [$settings['category'], $settings['quantity_unit'], $settings['cost_per_unit'], $settings['step']]);
        $measured = $service->validateConfirmedServingQuantities([
            $id => ['low' => 10, 'standard' => 20, 'high' => 30],
        ], $validated['quantities'], 'vi');
        $service->persist($dish, $input, [$id], 'medium', $prices, $validated['quantities'], $measured, 10, 0, 0);

        foreach (['low' => 10.0, 'standard' => 20.0, 'high' => 30.0] as $tier => $expected) {
            $row = $service->orderQuantitySnapshot($dish, $tier, null, 1)[0];
            $this->assertSame([$id, $expected, 'g'], [$row['ingredient_id'], $row['quantity'], $row['unit']]);
        }
        // Catalog purchase-cost updates must not recalculate staff-approved portions.
        $ingredient->update(['cost_per_unit' => 999999]);
        $this->assertSame([10.0, 20.0, 30.0], array_map(fn ($tier) => $service->orderQuantitySnapshot($dish, $tier, null, 1)[0]['quantity'], ['low', 'standard', 'high']));

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->validateConfirmedServingQuantities([
            $id => ['low' => 0, 'standard' => 20, 'high' => 20],
        ], $validated['quantities'], 'vi');

        $fixedType = DishType::create(['type_name' => 'Fixed price', 'supports_tiered_portions' => false]);
        $fixedDish = Dish::create(['dish_name' => 'Fixed price soup', 'image_url' => '00.jpg', 'type_id' => $fixedType->type_id]);
        $service->persistFixedPriceDish($fixedDish, [$id], 15000, [$id => 25]);
        $row = $service->orderQuantitySnapshot($fixedDish, 'standard', null, 1)[0];
        $this->assertSame([$id, 25.0, 'g'], [$row['ingredient_id'], $row['quantity'], $row['unit']]);
        $this->assertSame($id, IngredientStock::getOrCreateForDate('Older snapshot label', now()->toDateString(), 'vi', 'g', $id)->ingredient_id);
        $this->assertDatabaseCount('ingredients', 1);
    }
}
