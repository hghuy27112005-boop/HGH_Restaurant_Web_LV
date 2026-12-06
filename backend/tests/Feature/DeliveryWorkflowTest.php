<?php

namespace Tests\Feature;

use App\Models\Delivery;
use App\Models\BookingDeliveryTransfer;
use App\Models\Bill;
use App\Models\DeliveryReceiptCode;
use App\Models\Dish;
use App\Models\DishType;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\UserOrderTaskPermission;
use App\Models\UserNotificationPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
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
            'previous_booking_status' => 'confirmed',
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
        [$order, $delivery] = $this->paidDelivery('DELIVERY-UNSCHEDULED-1', 'D-UNSCHEDULED-1');
        $delivery->update([
            'delivery_status' => 'awaiting_review',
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

        $this->postJson($url, ['action' => 'prep_start'])->assertOk();
        $delivery->refresh();
        $order->refresh();
        $this->assertSame('preparing', $delivery->delivery_status);
        $this->assertNotNull($delivery->preparation_started_at);
        $this->assertSame($delivery->preparation_started_at->toDateTimeString(), $order->stock_deducted_at->toDateTimeString());
        $this->assertNull($delivery->preparation_estimated_at);
        $this->assertNotNull($delivery->ship_at);
        $this->assertNotNull($delivery->estimated_completion_at);
    }

    public function test_only_the_assigned_courier_can_verify_receipt_and_customer_must_confirm_completion(): void
    {
        $customer = User::factory()->create();
        $assignedCourier = User::factory()->create(['role' => 'staff']);
        $otherCourier = User::factory()->create(['role' => 'staff']);
        UserOrderTaskPermission::create(['user_id' => $assignedCourier->user_id, 'permissions' => ['courier', 'dispatch']]);
        UserOrderTaskPermission::create(['user_id' => $otherCourier->user_id, 'permissions' => ['courier', 'dispatch']]);
        $order = Order::create([
            'order_id' => 'DELIVERY-OTP-ORDER', 'user_id' => $customer->user_id,
            'order_type' => 'delivery', 'subtotal_price' => 1000,
        ]);
        $delivery = Delivery::create([
            'delivery_id' => 'D-OTP-ORDER', 'order_id' => $order->order_id, 'address' => 'Test address',
            'courier_user_id' => $assignedCourier->user_id, 'D_payment_status' => 'paid',
            'delivery_status' => 'awaiting_receipt_otp', 'delivery_started_at' => now(), 'courier_arrived_at' => now(),
        ]);
        DeliveryReceiptCode::create([
            'delivery_id' => $delivery->delivery_id, 'code_hash' => Hash::make('482913'), 'generation' => 1,
            'failed_attempts' => 0, 'sent_at' => now(), 'expires_at' => now()->addMinutes(5),
        ]);
        $url = "/api/admin/deliveries/{$delivery->delivery_id}/workflow";

        Sanctum::actingAs($otherCourier);
        $this->postJson($url, ['action' => 'verify_receipt_code', 'receipt_code' => '482913'])->assertForbidden();
        Sanctum::actingAs($assignedCourier);
        $this->postJson($url, ['action' => 'verify_receipt_code', 'receipt_code' => '000000'])->assertUnprocessable();
        $this->assertSame('awaiting_receipt_otp', $delivery->fresh()->delivery_status);
        $this->postJson($url, ['action' => 'verify_receipt_code', 'receipt_code' => '482913'])->assertOk();
        $this->assertSame('awaiting_customer', $delivery->fresh()->delivery_status);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/deliveries/{$delivery->delivery_id}/confirm-received")->assertForbidden();
        Sanctum::actingAs($customer);
        $this->postJson("/api/deliveries/{$delivery->delivery_id}/confirm-received")
            ->assertOk()->assertJsonPath('delivery_status', 'completed');
        $this->assertSame('completed', $delivery->fresh()->delivery_status);
        $this->assertNotNull($delivery->fresh()->delivered_at);
    }

    public function test_receipt_code_policy_is_short_lived_and_limits_attempts_with_a_resend_cooldown(): void
    {
        $this->assertSame(5, DeliveryReceiptCode::TTL_MINUTES);
        $this->assertSame(5, DeliveryReceiptCode::MAX_FAILED_ATTEMPTS);
        $this->assertSame(60, DeliveryReceiptCode::RESEND_COOLDOWN_SECONDS);
    }

    public function test_delivery_receipt_is_always_in_app_and_email_requires_the_users_opt_in(): void
    {
        Mail::fake();
        $customer = User::factory()->create();
        $service = app(\App\Services\UserNotificationService::class);

        $service->sendDeliveryReceiptCode($customer, 'D-PREFS-1', '482913', 1);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $customer->user_id,
            'type' => 'delivery_receipt_otp',
            'event_key' => 'delivery-receipt-otp:D-PREFS-1:1',
        ]);
        Mail::assertNothingSent();

        UserNotificationPreference::create([
            'user_id' => $customer->user_id,
            'type' => 'delivery_receipt_otp',
            'in_app_enabled' => false,
            'email_enabled' => true,
        ]);
        $service->sendDeliveryReceiptCode($customer, 'D-PREFS-1', '572804', 2);
        Mail::assertSent(\App\Mail\DeliveryReceiptCodeMail::class, 1);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $customer->user_id,
            'type' => 'delivery_receipt_otp',
            'event_key' => 'delivery-receipt-otp:D-PREFS-1:2',
        ]);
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
            'D_payment_status' => 'paid', 'delivery_status' => 'awaiting_review', 'estimated_duration_minutes' => 25,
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
