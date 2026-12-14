<?php

namespace Tests\Feature;

use App\Models\Delivery;
use App\Models\BookingDeliveryTransfer;
use App\Models\BookingTable;
use App\Models\Bill;
use App\Models\KitchenOrderRun;
use App\Models\Dish;
use App\Models\DishType;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\UserOrderTaskPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use App\Services\InventoryLedgerService;
use Tests\TestCase;

class DeliveryWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduled_delivery_prep_reminder_is_admin_only_localized_deduplicated_and_non_mutating(): void
    {
        Mail::fake();
        $this->travelTo(now()->startOfMinute());
        [$order, $delivery] = $this->paidDelivery('DELIVERY-REMINDER-1', 'D-REMINDER-1');
        $customer = $order->user;
        $admin = User::factory()->create(['role' => 'admin', 'preferred_language' => 'vi']);
        $staff = User::factory()->create(['role' => 'staff']);
        [$unscheduledOrder, $unscheduledDelivery] = $this->paidDelivery('DELIVERY-REMINDER-2', 'D-REMINDER-2');
        Bill::create([
            'bill_id' => 'INVOICE-REMINDER-1', 'order_id' => $order->order_id,
            'user_id' => $customer->user_id, 'total_price' => 1000,
            'payment_method' => 'vnpay', 'payment_confirmed_at' => now(),
        ]);
        $dueAt = now()->subMinutes(2);
        $delivery->update([
            'delivery_status' => 'scheduled', 'preferred_delivery_time' => '18:00',
            'preparation_estimated_at' => $dueAt,
        ]);
        $unscheduledDelivery->update([
            'delivery_status' => 'scheduled', 'preferred_delivery_time' => null,
            'preparation_estimated_at' => null,
        ]);

        \Illuminate\Support\Facades\Artisan::call('notifications:process-automatic');

        $eventKey = "kitchen-prep-delivery:{$admin->user_id}:{$order->order_id}";
        $notification = \App\Models\UserNotification::where('event_key', $eventKey)->firstOrFail();
        $payload = json_decode($notification->message, true);
        $this->assertSame('kitchen_prep_reminder', $notification->type);
        $this->assertSame('delivery', $payload['kind']);
        $this->assertSame('INVOICE-REMINDER-1', $payload['invoice_code']);
        $this->assertSame($customer->username, $payload['username']);
        $this->assertSame($dueAt->toIso8601String(), $payload['due_at']);
        $this->assertDatabaseMissing('user_notifications', [
            'user_id' => $customer->user_id, 'type' => 'kitchen_prep_reminder',
        ]);
        $this->assertDatabaseMissing('user_notifications', [
            'user_id' => $staff->user_id, 'type' => 'kitchen_prep_reminder',
        ]);
        $this->assertDatabaseMissing('user_notifications', [
            'event_key' => "kitchen-prep-delivery:{$admin->user_id}:{$unscheduledOrder->order_id}",
        ]);

        $viResponse = $this->actingAs($admin)->getJson('/api/notifications', ['Accept-Language' => 'vi'])->assertOk();
        $this->assertSame($eventKey, $viResponse->json('data.0.event_key'));
        $viMessage = $viResponse->json('data.0.message');
        $this->assertStringContainsString('INVOICE-REMINDER-1', $viMessage);
        $this->assertStringContainsString($customer->username, $viMessage);
        $this->assertStringContainsString('Đơn ship có hẹn', $viMessage);

        $enResponse = $this->getJson('/api/notifications', ['Accept-Language' => 'en'])->assertOk();
        $enMessage = $enResponse->json('data.0.message');
        $this->assertStringContainsString('INVOICE-REMINDER-1', $enMessage);
        $this->assertStringContainsString($customer->username, $enMessage);
        $this->assertStringContainsString('Scheduled delivery', $enMessage);
        $this->getJson('/api/notifications?type=kitchen_prep_reminder')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('unread_count', 1);
        $this->getJson('/api/notifications?type=delivery_preparing')->assertUnprocessable();

        \Illuminate\Support\Facades\Artisan::call('notifications:process-automatic');
        $this->assertSame(1, \App\Models\UserNotification::where('event_key', $eventKey)->count());
        $this->assertSame('scheduled', $delivery->fresh()->delivery_status);
        $this->assertNull($order->fresh()->stock_deducted_at);
        $this->assertNull($unscheduledOrder->fresh()->stock_deducted_at);
        Mail::assertNothingSent();
    }

    public function test_kitchen_reminder_feed_is_newest_first_and_loads_older_rows_by_cursor(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $rows = [
            ['id' => 'OLD', 'created_at' => now()->subDays(3)],
            ['id' => 'NEW', 'created_at' => now()],
            ['id' => 'MID', 'created_at' => now()->subDay()],
        ];
        foreach ($rows as $row) {
            $notification = \App\Models\UserNotification::create([
                'user_id' => $admin->user_id,
                'type' => 'kitchen_prep_reminder',
                'title' => 'Kitchen reminder',
                'message' => json_encode([
                    'kind' => 'delivery', 'order_id' => $row['id'], 'invoice_code' => $row['id'],
                    'username' => 'customer', 'due_at' => now()->toIso8601String(),
                ], JSON_THROW_ON_ERROR),
                'event_key' => "kitchen-prep-delivery:{$admin->user_id}:{$row['id']}",
            ]);
            $notification->forceFill(['created_at' => $row['created_at']])->save();
        }

        $firstPage = $this->actingAs($admin)->getJson('/api/notifications?type=kitchen_prep_reminder&limit=2')->assertOk();
        $this->assertSame([
            "kitchen-prep-delivery:{$admin->user_id}:NEW",
            "kitchen-prep-delivery:{$admin->user_id}:MID",
        ], array_column($firstPage->json('data'), 'event_key'));
        $this->assertTrue($firstPage->json('has_more'));
        $this->assertSame(3, $firstPage->json('unread_count'));

        $cursor = $firstPage->json('next_cursor');
        $lastPage = $this->getJson('/api/notifications?' . http_build_query([
            'type' => 'kitchen_prep_reminder', 'limit' => 2, 'cursor' => $cursor,
        ]))->assertOk();
        $this->assertSame(["kitchen-prep-delivery:{$admin->user_id}:OLD"], array_column($lastPage->json('data'), 'event_key'));
        $this->assertFalse($lastPage->json('has_more'));
        $this->assertSame(3, $lastPage->json('unread_count'));
    }

    public function test_transferred_booking_cannot_edit_delivery_time_and_address_edit_keeps_original_schedule(): void
    {
        [$order, $delivery] = $this->paidDelivery('BOOKING-EDIT-1', 'D-BOOKING-EDIT-1');
        $order->update(['order_type' => 'booking_table']);
        $customer = $order->user;
        $prepAt = now()->addHour();
        $shipAt = $prepAt->copy()->addMinutes(30);
        $delivery->update([
            'delivery_status' => 'scheduled',
            'shipping_fee' => 0,
            'preparation_estimated_at' => $prepAt,
            'cooking_at' => $prepAt,
            'ship_at' => $shipAt,
            'estimated_completion_at' => $shipAt->copy()->addMinutes(25),
        ]);
        BookingDeliveryTransfer::create([
            'order_id' => $order->order_id,
            'requested_by' => $customer->user_id,
            'status' => 'accepted',
            'address' => 'Original transfer address',
            'distance_km' => 2,
            'estimated_duration_minutes' => 25,
            'deadline_at' => now()->addHours(2),
            'requested_at' => now(),
            'previous_booking_status' => 'scheduled',
            'estimated_delivery_start_at' => $shipAt,
            'estimated_arrival_at' => $shipAt->copy()->addMinutes(25),
        ]);
        $distance = \Mockery::mock(\App\Services\DeliveryDistanceService::class);
        $distance->shouldReceive('calculateForAddress')->once()->with('New address')->andReturn([
            'lat' => 10.2, 'lng' => 106.2, 'distance_km' => 4.0, 'duration_minutes' => 45, 'shipping_fee' => 0,
        ]);
        $this->app->instance(\App\Services\DeliveryDistanceService::class, $distance);
        Sanctum::actingAs($customer);

        $this->postJson("/api/deliveries/{$delivery->delivery_id}/preview-modify", [
            'address' => 'New address', 'preferred_delivery_time' => '18:00',
        ])->assertStatus(422);
        $this->postJson("/api/deliveries/{$delivery->delivery_id}/modify", [
            'address' => 'New address', 'preferred_delivery_time' => '18:00',
        ])->assertStatus(422);
        $this->assertSame($prepAt->toDateTimeString(), $delivery->fresh()->preparation_estimated_at->toDateTimeString());

        $this->postJson("/api/deliveries/{$delivery->delivery_id}/modify", [
            'address' => 'New address',
        ])->assertOk();

        $delivery->refresh();
        $this->assertSame($prepAt->toDateTimeString(), $delivery->preparation_estimated_at->toDateTimeString());
        $this->assertSame($prepAt->toDateTimeString(), $delivery->cooking_at->toDateTimeString());
        $this->assertSame($shipAt->toDateTimeString(), $delivery->ship_at->toDateTimeString());
        $this->assertSame($shipAt->copy()->addMinutes(45)->toDateTimeString(), $delivery->estimated_completion_at->toDateTimeString());
        $this->assertEquals(0, $delivery->shipping_fee);
        $this->assertSame('New address', $delivery->address);
    }

    public function test_unscheduled_delivery_has_no_estimates_until_kitchen_start_and_stock_is_consumed_then(): void
    {
        [$order, $delivery] = $this->paidDelivery('D-UNSCHED-01', 'D-UNSCHED-01');
        $delivery->update([
            'delivery_status' => 'waiting_approval',
            'preferred_delivery_time' => null,
            'preparation_estimated_at' => null,
            'cooking_at' => null,
            'ship_at' => null,
            'estimated_completion_at' => null,
        ]);

        $this->assertSame(['date' => now()->toDateString(), 'immediate' => true], \App\Models\Stock::planOrder($order));
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $url = "/api/admin/deliveries/{$delivery->delivery_id}/workflow";
        $this->postJson($url, ['action' => 'prep_start'])->assertStatus(409);
        $this->postJson($url, ['action' => 'accept'])->assertOk();
        $this->assertNull($delivery->fresh()->preparation_estimated_at);
        $this->assertNull($delivery->fresh()->ship_at);
        $this->assertNull($delivery->fresh()->estimated_completion_at);
        $this->assertNull($order->fresh()->stock_deducted_at);

        $actorId = (int) auth()->user()->user_id;
        \App\Models\Stock::consumeReservationForOrder($order->fresh('items'), $actorId);
        KitchenOrderRun::create([
            'order_id' => $order->order_id,
            'status' => 'cooking',
            'demand_at' => now(),
            'accepted_at' => now(),
            'accepted_by' => $actorId,
        ]);
        $stockConsumedAt = $order->fresh()->stock_deducted_at;

        $this->postJson($url, ['action' => 'prep_start'])->assertOk();
        $delivery->refresh();
        $order->refresh();
        $this->assertSame('preparing', $delivery->delivery_status);
        $this->assertNotNull($delivery->preparation_started_at);
        $this->assertSame((string) $stockConsumedAt, (string) $order->stock_deducted_at);
        $this->assertNotNull($delivery->preparation_estimated_at);
        $this->assertNotNull($delivery->ship_at);
        $this->assertNotNull($delivery->estimated_completion_at);
    }

    public function test_courier_claim_arrival_and_customer_completion_follow_new_state_flow(): void
    {
        $customer = User::factory()->create();
        $assignedCourier = User::factory()->create(['role' => 'staff']);
        $otherCourier = User::factory()->create(['role' => 'staff']);
        $admin = User::factory()->create(['role' => 'admin']);
        UserOrderTaskPermission::create(['user_id' => $admin->user_id, 'permissions' => ['dispatch']]);
        UserOrderTaskPermission::create(['user_id' => $assignedCourier->user_id, 'permissions' => ['courier']]);
        UserOrderTaskPermission::create(['user_id' => $otherCourier->user_id, 'permissions' => ['courier']]);
        $order = Order::create([
            'order_id' => 'D-COURIER-01', 'user_id' => $customer->user_id,
            'order_type' => 'booking_table', 'subtotal_price' => 1000, 'stock_deducted_at' => now(),
        ]);
        $order->forceFill(['stock_deducted_at' => now()])->save();
        BookingTable::create([
            'booking_id' => 'BK-COURIER-01', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => today()->toDateString(),
            'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'converted_to_delivery',
        ]);
        BookingDeliveryTransfer::create([
            'order_id' => $order->order_id, 'requested_by' => $customer->user_id,
            'status' => 'accepted', 'address' => 'Test address', 'distance_km' => 1,
            'estimated_duration_minutes' => 5, 'deadline_at' => now()->addHour(), 'requested_at' => now(), 'reviewed_at' => now(),
            'estimated_delivery_start_at' => now(), 'estimated_arrival_at' => now()->addMinutes(5),
        ]);
        $delivery = Delivery::create([
            'delivery_id' => 'D-COURIER-01', 'order_id' => $order->order_id, 'address' => 'Test address',
            'courier_dispatch_published_at' => now(), 'ready_at' => now(), 'preparation_started_at' => now()->subMinutes(10),
            'D_payment_status' => 'paid', 'delivery_status' => 'prepared',
        ]);
        KitchenOrderRun::create([
            'order_id' => $order->order_id, 'status' => 'completed', 'demand_at' => now(),
            'accepted_at' => now(), 'accepted_by' => $admin->user_id, 'completed_at' => now(),
        ]);
        $url = "/api/courier/deliveries/{$delivery->delivery_id}";

        Sanctum::actingAs($otherCourier);
        $this->postJson("{$url}/claim")->assertOk();
        $this->assertSame('prepared', $delivery->fresh()->delivery_status);
        $this->assertSame($otherCourier->user_id, $delivery->fresh()->courier_user_id);
        $this->assertDatabaseHas('user_notifications', ['type' => 'courier_claimed']);

        Sanctum::actingAs($assignedCourier);
        $this->postJson("{$url}/arrived")->assertForbidden();
        Sanctum::actingAs($admin);
        $startResponse = $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'start_delivery']);
        $startResponse->assertOk();

        Sanctum::actingAs($otherCourier);
        $this->postJson("{$url}/arrived")->assertOk();
        $this->assertSame('shipping', $delivery->fresh()->delivery_status);
        $this->assertNotNull($delivery->fresh()->courier_arrived_at);
        $this->assertDatabaseHas('user_notifications', ['type' => 'courier_arrived']);

        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'confirm_arrival'])->assertOk();
        $this->assertSame('awaiting_customer', $delivery->fresh()->delivery_status);
        Sanctum::actingAs($customer);
        $this->postJson("/api/deliveries/{$delivery->delivery_id}/confirm-received")
            ->assertOk()->assertJsonPath('delivery_status', 'completed');
        $this->assertSame('completed', $delivery->fresh()->delivery_status);
    }
    private function paidDelivery(string $orderId, string $deliveryId): array
    {
        $customer = User::factory()->create();
        $order = Order::create([
            'order_id' => $orderId, 'user_id' => $customer->user_id,
            'order_type' => 'delivery', 'subtotal_price' => 1000,
        ]);
        $delivery = Delivery::create([
            'delivery_id' => $deliveryId, 'order_id' => $order->order_id, 'address' => 'Test address',
            'D_payment_status' => 'paid', 'delivery_status' => 'waiting_approval', 'estimated_duration_minutes' => 25,
        ]);
        $type = DishType::create(['type_name' => "type-{$orderId}", 'supports_tiered_portions' => false]);
        $dish = Dish::create(['dish_name' => "Dish {$orderId}", 'image_url' => '00.jpg', 'type_id' => $type->type_id, 'price' => 1000]);
        $ingredient = Ingredient::create([
            'ingredient_key' => "ingredient-{$orderId}", 'ingredient_name' => 'Test rice', 'ingredient_name_vi' => 'Gạo thử',
            'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000,
            'preparation_basis' => 'input_weight',
        ]);
        app(InventoryLedgerService::class)->receivePurchase($ingredient->ingredient_id, 1, 'kg', 20000, null);
        OrderItem::create([
            'order_id' => $order->order_id, 'dish_id' => $dish->dish_id, 'quantity' => 1, 'unit_price' => 1000,
            'ingredient_quantities_snapshot' => [['ingredient_id' => $ingredient->ingredient_id, 'ingredient_name' => 'Test rice', 'quantity' => 100, 'unit' => 'g']],
        ]);
        $order->load('items');
        \App\Models\Stock::reserveForOrder($order, today()->toDateString());

        return [$order, $delivery];
    }
}
