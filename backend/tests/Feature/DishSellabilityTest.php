<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Delivery;
use App\Models\Dish;
use App\Models\DishRecipeVersion;
use App\Models\DishType;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Stock;
use App\Models\User;
use App\Services\InventoryLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DishSellabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_dish_is_hidden_from_customer_menu_but_visible_to_admin_for_repair(): void
    {
        [$legacy] = $this->makeDish('Legacy soup', false);
        [$published] = $this->makeDish('Published soup', true);

        $this->getJson('/api/dishes')->assertOk()
            ->assertJsonFragment(['dish_id' => $published->dish_id])
            ->assertJsonMissing(['dish_id' => $legacy->dish_id]);
        $this->getJson('/api/dishes/' . $legacy->dish_id)->assertNotFound();
        $this->getJson('/api/dishes/' . $published->dish_id)->assertOk();

        $admin = User::create(['username' => 'sellability-admin', 'email' => 'sellability-admin@example.test', 'role' => 'admin']);
        Sanctum::actingAs($admin);
        $response = $this->getJson('/api/admin/dishes')->assertOk();
        $rows = collect($response->json());
        $legacyRow = $rows->firstWhere('dish_id', $legacy->dish_id);
        $this->assertNotNull($legacyRow, 'Admins must still be able to find legacy dishes and repair their recipe.');
        $this->assertNull($legacyRow['has_published_recipe']);
        $this->assertSame(1, (int) $rows->firstWhere('dish_id', $published->dish_id)['has_published_recipe']);
    }

    public function test_cart_and_vnpay_reject_legacy_recipe_and_allow_published_recipe(): void
    {
        [$legacy, $ingredient] = $this->makeDish('Legacy dish', false);
        [$published] = $this->makeDish('Published dish', true, $ingredient);
        $user = User::create(['username' => 'sellability-customer', 'email' => 'sellability-customer@example.test', 'phone' => '0900000000']);
        Sanctum::actingAs($user);

        $this->postJson('/api/cart/check-ingredients', ['items' => [['dish_id' => $legacy->dish_id, 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->postJson('/api/cart/check-ingredients', ['items' => [['dish_id' => $published->dish_id, 'quantity' => 1]]])
            ->assertOk();

        $legacyVnpayOrder = $this->makeUnpaidDeliveryOrder('LEGACY-VNPAY', $user, $legacy, $ingredient);
        $this->postJson('/api/vnpay/create-payment-url', ['order_id' => $legacyVnpayOrder->order_id])
            ->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertSame(0, \App\Models\IngredientReservation::where('order_id', $legacyVnpayOrder->order_id)->count());
    }

    public function test_booking_checkout_rejects_legacy_recipe_before_creating_order(): void
    {
        [$legacy] = $this->makeDish('Legacy booking dish', false);
        $user = User::create(['username' => 'legacy-booking-customer', 'email' => 'legacy-booking-customer@example.test', 'tele_number' => '0900000001']);
        Sanctum::actingAs($user);
        $this->seed(\Database\Seeders\RestaurantTablesSeeder::class);

        $response = $this->postJson('/api/bills', [
            'order_type' => 'booking_table',
            'items' => [['dish_id' => $legacy->dish_id, 'quantity' => 1]],
            'booking_table' => [
                'tables' => [18, 19], 'guest_count' => 8, 'together' => true, 'required_floor' => 2,
                'start_date' => now()->addDays(2)->format('Y-m-d'), 'start_time' => '12:00', 'end_time' => '13:00',
            ],
        ], ['Accept-Language' => 'vi']);

        $response->assertUnprocessable()
            ->assertJsonPath('code', 'recipe_variant_invalid')
            ->assertJsonPath('message', 'Một hoặc nhiều món chưa được bán vì chưa có phiên bản công thức được duyệt và công bố.');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('bills', 0);
    }

    public function test_customer_checkout_rejects_legacy_customization_payload_and_standard_snapshot_uses_restaurant_recipe(): void
    {
        [$published, $ingredient] = $this->makeDish('Published original recipe', true);
        $user = User::create(['username' => 'standard-recipe-customer', 'email' => 'standard-recipe@example.test', 'tele_number' => '0900000002']);
        Sanctum::actingAs($user);

        $this->postJson('/api/bills', [
            'order_type' => 'booking_table',
            'items' => [[
                'dish_id' => $published->dish_id, 'quantity' => 1, 'price_tier' => 'standard',
                'customization_id' => 999,
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.customization_id');
        $this->assertDatabaseCount('orders', 0);

        $snapshot = app(\App\Services\TieredRecipeService::class)->orderPricingSnapshot(
            $published, 'standard', null, (int) $user->user_id
        );
        $this->assertSame([[
            'ingredient_id' => (int) $ingredient->ingredient_id,
            'name' => 'Bột thử', 'quantity' => 50.0, 'unit' => 'g', 'unit_cost_snapshot' => null,
        ]], $snapshot['ingredient_quantities']);
        $this->assertSame(0, $snapshot['price_adjustment']);
    }

    public function test_cart_line_limit_groups_by_dish_and_portion_without_legacy_customization_id(): void
    {
        [$dish] = $this->makeDish('Cart line limit recipe', true);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        Stock::assertCartLineLimits([
            ['dish_id' => $dish->dish_id, 'customization_id' => 10, 'price_tier' => 'standard', 'quantity' => 26],
            ['dish_id' => $dish->dish_id, 'customization_id' => 11, 'price_tier' => 'standard', 'quantity' => 25],
        ]);
    }

    public function test_recommendations_only_send_and_return_published_dishes(): void
    {
        [$favorite] = $this->makeDish('Published favorite', true);
        [$candidate] = $this->makeDish('Published candidate', true);
        [$legacy] = $this->makeDish('Legacy candidate', false);

        $this->mock(\App\Services\GeminiChatbotService::class)
            ->shouldReceive('recommendDishesByFavorites')->once()
            ->with(
                \Mockery::on(fn ($rows) => collect($rows)->pluck('dish_id')->all() === [$favorite->dish_id]),
                \Mockery::on(fn ($rows) => collect($rows)->pluck('dish_id')->all() === [$candidate->dish_id])
            )
            ->andReturn([$candidate->dish_id, $legacy->dish_id]);

        $this->postJson('/api/recommendations', ['favorite_dish_ids' => [$favorite->dish_id]])
            ->assertOk()
            ->assertJsonFragment(['dish_id' => $candidate->dish_id])
            ->assertJsonMissing(['dish_id' => $legacy->dish_id]);
    }

    private function makeDish(string $name, bool $published, ?Ingredient $existingIngredient = null): array
    {
        static $index = 0;
        $index++;
        $type = DishType::create(['type_name' => 'Sellability ' . $index, 'supports_tiered_portions' => false]);
        $dish = Dish::create(['dish_name' => $name, 'dish_name_en' => $name, 'image_url' => '00.jpg', 'type_id' => $type->type_id, 'price' => 1000, 'is_active' => true]);
        $ingredient = $existingIngredient ?: Ingredient::create([
            'ingredient_key' => 'sellability-' . $index, 'ingredient_name' => 'Test flour', 'ingredient_name_vi' => 'Bột thử',
            'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg',
            'purchase_to_stock_factor' => 1000, 'preparation_basis' => 'input_weight',
        ]);
        \App\Models\DishIngredientRule::create([
            'dish_id' => $dish->dish_id, 'ingredient_id' => $ingredient->ingredient_id,
            'role' => 'required_fixed', 'slot_key' => 'fixed-' . $index, 'sort_order' => 0,
        ]);
        \App\Models\DishRecipeMeasurement::create([
            'dish_id' => $dish->dish_id, 'ingredient_id' => $ingredient->ingredient_id,
            'quantity_unit' => 'g', 'quantity_standard' => 50, 'is_variable' => false,
        ]);
        if ($published) {
            DishRecipeVersion::create([
                'dish_id' => $dish->dish_id, 'version' => 1, 'status' => 'published',
                'snapshot' => [
                    'dish_name' => $name, 'dish_name_en' => $name,
                    'ingredients_text' => 'Test flour', 'ingredients_text_en' => 'Test flour',
                    'instructions' => 'Cook the dish.', 'instructions_en' => 'Cook the dish.',
                    'ingredients' => [[
                        'ingredient_id' => $ingredient->ingredient_id, 'role' => 'required_fixed',
                        'quantities' => ['unit' => 'g', 'standard' => 50],
                    ]],
                ],
            ]);
        }
        return [$dish, $ingredient];
    }

    private function makeUnpaidDeliveryOrder(string $id, User $user, Dish $dish, Ingredient $ingredient): Order
    {
        $order = Order::create(['order_id' => $id, 'user_id' => $user->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        OrderItem::create([
            'order_id' => $id, 'dish_id' => $dish->dish_id, 'quantity' => 1, 'unit_price' => 1000,
            'ingredient_quantities_snapshot' => [['ingredient_id' => $ingredient->ingredient_id, 'name' => 'Test flour', 'quantity' => 50, 'unit' => 'g']],
        ]);
        Delivery::create([
            'delivery_id' => 'D-' . $id, 'order_id' => $id, 'address' => 'Test address',
            'delivery_status' => 'waiting_payment', 'D_payment_status' => 'unpaid',
        ]);
        return $order->fresh('items', 'delivery');
    }
}
