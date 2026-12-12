<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BookingDeliveryTransfer;
use App\Models\BookingTable;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderWorkflowEvent;
use App\Models\User;
use App\Services\DeliveryDistanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Transfer no longer creates packaging charges or separate VNPay payments. */
class BookingTransferPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        Mail::fake();
        Http::preventStrayRequests();
    }

    public function test_request_and_accept_transfer_keep_original_paid_bill_without_extra_payment(): void
    {
        [$transfer, $order, $admin] = $this->requestTransfer('NOCHARGE');
        Sanctum::actingAs($admin);
        $this->postJson("/api/booking-delivery-transfers/{$transfer->transfer_id}/review", ['action' => 'accept'])->assertOk();
        $this->assertDatabaseHas('deliveries', ['order_id' => $order->order_id, 'delivery_status' => 'scheduled', 'D_payment_status' => 'paid', 'shipping_fee' => 0]);
        $this->assertDatabaseHas('booking_tables', ['order_id' => $order->order_id, 'booking_status' => 'converted_to_delivery']);
        $this->assertSame('booking_table', $order->fresh()->order_type);
        $this->assertDatabaseCount('bills', 1);
        $this->assertDatabaseCount('booking_delivery_transfer_payments', 0);
    }

    public function test_repeated_acceptance_does_not_duplicate_delivery_or_charge(): void
    {
        [$transfer, $order, $admin] = $this->requestTransfer('REPEAT');
        Sanctum::actingAs($admin);
        $url = "/api/booking-delivery-transfers/{$transfer->transfer_id}/review";
        $this->postJson($url, ['action' => 'accept'])->assertOk();
        $this->postJson($url, ['action' => 'accept'])->assertOk();
        $this->assertSame(1, Delivery::where('order_id', $order->order_id)->count());
        $this->assertSame(1, OrderWorkflowEvent::where('order_id', $order->order_id)->where('action', 'transfer_accepted')->count());
        $this->assertDatabaseCount('booking_delivery_transfer_payments', 0);
    }

    public function test_invalid_review_action_leaves_transfer_pending_without_payment(): void
    {
        [$transfer, $order, $admin] = $this->requestTransfer('INVALID');
        Sanctum::actingAs($admin);
        $this->postJson("/api/booking-delivery-transfers/{$transfer->transfer_id}/review", ['action' => 'pay_packaging'])->assertUnprocessable();
        $this->assertSame('awaiting_dispatch', $transfer->fresh()->status);
        $this->assertDatabaseMissing('deliveries', ['order_id' => $order->order_id]);
        $this->assertDatabaseCount('booking_delivery_transfer_payments', 0);
    }

    public function test_expired_transfer_cannot_be_accepted_or_create_delivery(): void
    {
        [$transfer, $order, $admin] = $this->requestTransfer('EXPIRED');
        $transfer->update(['deadline_at' => now()->subMinute()]);
        Sanctum::actingAs($admin);
        $this->postJson("/api/booking-delivery-transfers/{$transfer->transfer_id}/review", ['action' => 'accept'])->assertConflict();
        $this->assertDatabaseMissing('deliveries', ['order_id' => $order->order_id]);
        $this->assertDatabaseCount('booking_delivery_transfer_payments', 0);
        $this->assertDatabaseCount('refund_requests', 0);
    }

    public function test_other_customer_cannot_request_transfer_of_paid_booking(): void
    {
        [$transfer, $order] = $this->requestTransfer('OWNER');
        Sanctum::actingAs(User::factory()->create(['role' => 'user']));
        $this->postJson('/api/booking-delivery-transfers', ['order_id' => $order->order_id, 'address' => 'Other address', 'reason' => 'Try another account'])->assertForbidden();
        $this->assertSame(1, BookingDeliveryTransfer::where('order_id', $order->order_id)->count());
        $this->assertDatabaseCount('booking_delivery_transfer_payments', 0);
    }

    public function test_customer_cancellation_after_transfer_waits_for_admin_and_refunds_only_original_bill(): void
    {
        [$transfer, $order, $admin] = $this->requestTransfer('CANCEL');
        Sanctum::actingAs($admin);
        $this->postJson("/api/booking-delivery-transfers/{$transfer->transfer_id}/review", ['action' => 'accept'])->assertOk();
        Sanctum::actingAs($order->user);
        $id = $this->postJson("/api/orders/{$order->order_id}/refund-request", ['request_reason' => 'Unable to attend', 'bank_account_number' => '1234567890', 'bank_name' => 'Test Bank', 'account_holder_name' => 'Test Customer'])->assertOk()->assertJsonPath('data.status', 'cancellation_pending')->json('data.refund_request_id');
        $this->assertDatabaseHas('deliveries', ['order_id' => $order->order_id, 'delivery_status' => 'cancellation_pending', 'D_payment_status' => 'paid']);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/refunds/{$id}/approve-cancellation")->assertOk();
        $this->assertDatabaseHas('refund_requests', ['order_id' => $order->order_id, 'status' => 'pending', 'amount' => 1000]);
        $this->assertDatabaseHas('deliveries', ['order_id' => $order->order_id, 'delivery_status' => 'cancelled', 'D_payment_status' => 'refund_pending']);
        $this->assertDatabaseCount('booking_delivery_transfer_payments', 0);
    }

    private function requestTransfer(string $id): array
    {
        $customer = User::factory()->create(['role' => 'user']);
        $admin = User::factory()->create(['role' => 'admin']);
        $order = Order::create(['order_id' => $id, 'user_id' => $customer->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 1000]);
        Bill::create(['bill_id' => 'B-'.$id, 'order_id' => $id, 'user_id' => $customer->user_id, 'total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now()]);
        BookingTable::create(['booking_id' => 'BK-'.$id, 'order_id' => $id, 'table_number' => 1, 'booking_date' => today()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00', 'B_payment_status' => 'paid', 'booking_status' => 'scheduled']);
        $route = \Mockery::mock(DeliveryDistanceService::class);
        $route->shouldReceive('calculateForAddress')->once()->andReturn(['lat' => 10.1, 'lng' => 106.1, 'distance_km' => 3.5, 'duration_minutes' => 25]);
        $this->app->instance(DeliveryDistanceService::class, $route);
        Sanctum::actingAs($customer);
        $response = $this->postJson('/api/booking-delivery-transfers', ['order_id' => $id, 'address' => '10 Test Road', 'reason' => 'Please deliver instead'])->assertOk()->assertJsonPath('data.status', 'awaiting_dispatch');

        return [BookingDeliveryTransfer::findOrFail($response->json('data.transfer_id')), $order, $admin];
    }
}
