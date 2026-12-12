<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserNotification;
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
    }
}
