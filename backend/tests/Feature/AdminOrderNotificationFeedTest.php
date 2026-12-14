<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserNotification;
use App\Models\Order;
use App\Models\Bill;
use App\Models\Delivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminOrderNotificationFeedTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_feed_filters_courier_notifications_and_localizes_the_payload(): void
    {
        $admin = User::create(['username' => 'notice-admin', 'email' => 'notice-admin@example.test', 'role' => 'admin', 'preferred_language' => 'vi']);
        Sanctum::actingAs($admin);

        foreach (['courier_claimed', 'courier_arrived'] as $type) {
            $payload = json_encode([
                'kind' => 'delivery', 'delivery_id' => 28, 'bill_id' => '0712261028',
                'username' => 'demo-customer', 'courier' => 'unknown',
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            UserNotification::create([
                'user_id' => $admin->user_id, 'type' => $type,
                'title' => $payload, 'message' => $payload, 'event_key' => "{$type}:28:{$admin->user_id}",
            ]);
        }
        UserNotification::create([
            'user_id' => $admin->user_id, 'type' => 'delivery_preparing',
            'title' => 'Delivery update', 'message' => 'Customer notice', 'event_key' => 'delivery-preparing:28',
        ]);

        $vi = $this->getJson('/api/notifications?types=courier_claimed,courier_arrived&limit=10', ['Accept-Language' => 'vi'])
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('unread_count', 2);
        $viRows = collect($vi->json('data'));
        $this->assertContains('Shipper đã nhận đơn', $viRows->pluck('title')->all());
        $this->assertStringContainsString('0712261028', $viRows->pluck('message')->implode(' '));
        $this->assertStringContainsString('demo-customer', $viRows->pluck('message')->implode(' '));

        $en = $this->getJson('/api/notifications?types=courier_claimed,courier_arrived&limit=10', ['Accept-Language' => 'en'])
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('unread_count', 2);
        $enRows = collect($en->json('data'));
        $this->assertContains('Courier has arrived', $enRows->pluck('title')->all());
        $this->assertStringContainsString('Please confirm arrival', $enRows->pluck('message')->implode(' '));

        $adminBellTypes = implode(',', [
            'kitchen_prep_reminder', 'cancellation_request', 'kitchen_order_completed',
            'kitchen_stock_shortage', 'courier_claimed', 'courier_arrived',
        ]);
        $this->getJson('/api/notifications?' . http_build_query(['types' => $adminBellTypes, 'limit' => 10]))
            ->assertOk();
    }

    public function test_cancellation_notice_uses_delivery_type_for_converted_booking_order(): void
    {
        $admin = User::create(['username' => 'cancel-admin', 'email' => 'cancel-admin@example.test', 'role' => 'admin', 'preferred_language' => 'vi']);
        $customer = User::factory()->create(['role' => 'user']);
        $order = Order::create(['order_id' => 'NOTICE-CONVERTED', 'user_id' => $customer->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 1000]);
        Bill::create(['bill_id' => '1412261026', 'order_id' => $order->order_id, 'user_id' => $customer->user_id, 'total_price' => 1000, 'payment_method' => 'vnpay']);
        Delivery::create(['delivery_id' => 'D-NOTICE', 'order_id' => $order->order_id, 'address' => 'Test address', 'delivery_status' => 'cancellation_pending']);
        UserNotification::create([
            'user_id' => $admin->user_id,
            'type' => 'cancellation_request',
            'title' => 'Khách yêu cầu hủy đơn',
            // Older notice was persisted with the original booking type.
            'message' => json_encode(['kind' => 'cancellation_request', 'order_type' => 'booking_table', 'bill_id' => '1412261026', 'username' => 'demo-user'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'event_key' => 'customer-cancellation-request:' . $order->order_id . ':' . $admin->user_id,
        ]);

        Sanctum::actingAs($admin);
        $response = $this->getJson('/api/notifications?types=cancellation_request&limit=10', ['Accept-Language' => 'vi'])
            ->assertOk()->assertJsonCount(1, 'data');
        $message = $response->json('data.0.message');
        $this->assertStringContainsString('Đơn đặt ship 1412261026', $message);
        $this->assertStringNotContainsString('Đơn đặt bàn 1412261026', $message);
    }
}
