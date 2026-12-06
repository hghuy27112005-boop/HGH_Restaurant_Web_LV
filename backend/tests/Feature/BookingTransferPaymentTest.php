<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BookingDeliveryTransfer;
use App\Models\BookingDeliveryTransferPayment;
use App\Models\BookingTable;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BookingTransferPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_packaging_vnpay_ipn_settles_once_and_only_opens_dispatch_review(): void
    {
        config(['vnpay.hash_secret' => 'transfer-test-secret']);
        [$transfer, $payment] = $this->pendingTransfer('TRANSFER-PAY-1', 10000);

        $this->sendIpn($payment->txn_ref, 1000000)->assertOk()->assertJsonPath('RspCode', '00');
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(10000, $payment->fresh()->provider_amount);
        $this->assertSame('awaiting_dispatch', $transfer->fresh()->status);
        $this->assertSame('paid', $transfer->fresh()->additional_payment_status);
        $this->assertDatabaseHas('booking_tables', ['order_id' => $transfer->order_id, 'booking_status' => 'awaiting_review', 'B_payment_status' => 'paid']);
        $this->assertDatabaseCount('bills', 0);

        $this->sendIpn($payment->txn_ref, 1000000)->assertOk()->assertJsonPath('Message', 'Payment already processed');
        $this->assertDatabaseCount('order_workflow_events', 1);
        $this->assertSame('awaiting_dispatch', $transfer->fresh()->status);
    }

    public function test_local_return_settles_packaging_attempt_and_later_ipn_is_idempotent(): void
    {
        config([
            'app.env' => 'local', 'app.frontend_url' => 'http://localhost:8000',
            'vnpay.local_return_settlement' => true, 'vnpay.tmn_code' => 'TESTCODE',
            'vnpay.hash_secret' => 'transfer-test-secret',
        ]);
        [$transfer, $payment] = $this->pendingTransfer('LOCALRET', 10000);
        $query = $this->signedCallbackQuery($payment->txn_ref, 1000000);

        $this->get('/vnpay/return?' . http_build_query($query))->assertRedirect();
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('paid', $transfer->fresh()->additional_payment_status);
        $this->assertSame('awaiting_dispatch', $transfer->fresh()->status);
        $this->assertDatabaseCount('bills', 0);

        $this->getJson('/api/vnpay/ipn?' . http_build_query($query))
            ->assertOk()->assertJsonPath('Message', 'Payment already processed');
        $this->assertSame(1, \App\Models\OrderWorkflowEvent::where('order_id', $transfer->order_id)->where('action', 'packaging_fee_paid')->count());
    }

    public function test_late_or_wrong_amount_packaging_charge_becomes_refund_pending_and_simulation_is_idempotent(): void
    {
        config(['vnpay.hash_secret' => 'transfer-test-secret']);
        [$transfer, $payment, $admin] = $this->pendingTransfer('TRANSFER-PAY-2', 10000, true);

        $this->sendIpn($payment->txn_ref, 900000)->assertOk()->assertJsonPath('RspCode', '00');
        $this->assertSame('refund_pending', $payment->fresh()->status);
        $this->assertSame(9000, $payment->fresh()->provider_amount);
        $this->assertSame('refund_pending', $transfer->fresh()->additional_payment_status);
        $this->assertSame('cancelled', $transfer->fresh()->status);

        Sanctum::actingAs($admin);
        $path = "/api/admin/booking-delivery-transfers/{$transfer->transfer_id}/packaging-refund";
        $this->postJson($path)->assertOk();
        $this->postJson($path)->assertOk();
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame('SIM-PACKAGING-REFUND-' . $payment->transfer_payment_id, $payment->fresh()->refund_reference);
        $this->assertSame(1, $transfer->payments()->where('status', 'refunded')->count());
        $this->assertSame(1, \App\Models\OrderWorkflowEvent::where('action', 'packaging_fee_refunded')->count());
    }

    public function test_failed_transfer_payment_attempt_does_not_consume_or_cancel_transfer(): void
    {
        config(['vnpay.hash_secret' => 'transfer-test-secret']);
        [$transfer, $payment] = $this->pendingTransfer('TRANSFER-PAY-3', 10000);

        $this->sendIpn($payment->txn_ref, 1000000, '24', '02')->assertOk();
        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('awaiting_additional_payment', $transfer->fresh()->status);
        $this->assertSame('pending', $transfer->fresh()->additional_payment_status);
    }

    public function test_no_show_expires_packaging_attempt_and_late_success_is_refund_pending_not_transfer(): void
    {
        config(['vnpay.hash_secret' => 'transfer-test-secret']);
        [$transfer, $payment, $admin] = $this->pendingTransfer('TRANSFER-NOSHOW-1', 10000, true);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/bookings/{$transfer->order_id}/workflow", ['action' => 'accept'])->assertOk();

        Carbon::setTestNow(now()->addHours(3));
        $this->postJson("/api/admin/bookings/{$transfer->order_id}/workflow", ['action' => 'no_show'])->assertOk();
        $this->assertSame('expired', $transfer->fresh()->status);
        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('failed', $transfer->fresh()->additional_payment_status);

        $this->sendIpn($payment->txn_ref, 1000000)->assertOk()->assertJsonPath('RspCode', '00');
        $this->assertSame('cancelled', $transfer->fresh()->status);
        $this->assertSame('refund_pending', $transfer->fresh()->additional_payment_status);
        $this->assertSame('refund_pending', $payment->fresh()->status);
        $this->assertDatabaseMissing('deliveries', ['order_id' => $transfer->order_id]);

        $this->sendIpn($payment->txn_ref, 1000000)->assertOk()->assertJsonPath('Message', 'Payment already processed');
        $this->assertSame(1, \App\Models\OrderWorkflowEvent::where('order_id', $transfer->order_id)->where('action', 'packaging_payment_refund_pending')->count());
        Carbon::setTestNow();
    }

    public function test_customer_cancellation_of_accepted_transfer_cancels_delivery_and_flags_packaging_refund(): void
    {
        [$transfer, $payment, $admin] = $this->pendingTransfer('TRANSFER-CANCEL-1', 10000, true);
        $payment->update(['status' => 'paid', 'provider_amount' => 10000, 'provider_transaction_no' => 'PACKAGING-TXN', 'paid_at' => now()]);
        $transfer->update(['status' => 'accepted', 'additional_payment_status' => 'paid']);
        BookingTable::where('order_id', $transfer->order_id)->update(['booking_status' => 'converted_to_delivery', 'preparation_estimated_at' => now()->addMinutes(30)]);
        Delivery::create([
            'delivery_id' => 'TRANSFER-CANCEL-D', 'order_id' => $transfer->order_id, 'address' => $transfer->address,
            'D_payment_status' => 'paid', 'delivery_status' => 'scheduled',
            'preparation_estimated_at' => now()->addMinutes(30), 'cooking_at' => now()->addMinutes(30),
        ]);
        Bill::create([
            'bill_id' => 'TRANSFER-CANCEL-B', 'order_id' => $transfer->order_id, 'user_id' => $transfer->requested_by,
            'total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now(),
            'vnp_transaction_no' => 'MAIN-TXN', 'vnp_paid_at' => now(),
        ]);

        $user = User::findOrFail($transfer->requested_by);
        Sanctum::actingAs($user);
        $this->postJson('/api/orders/' . $transfer->order_id . '/refund-request', ['request_reason' => 'Unable to attend'])->assertOk()
            ->assertJsonPath('data.status', 'pending');

        $this->assertSame('cancelled', $transfer->fresh()->status);
        $this->assertSame('refund_pending', $transfer->fresh()->additional_payment_status);
        $this->assertSame('refund_pending', $payment->fresh()->status);
        $this->assertDatabaseHas('deliveries', ['order_id' => $transfer->order_id, 'delivery_status' => 'cancelled', 'D_payment_status' => 'refund_pending']);
        $this->assertDatabaseHas('booking_tables', ['order_id' => $transfer->order_id, 'booking_status' => 'cancelled', 'B_payment_status' => 'refund_pending']);
        $this->assertDatabaseHas('refund_requests', ['order_id' => $transfer->order_id, 'status' => 'pending', 'customer_cancelled' => true]);
    }

    private function pendingTransfer(string $suffix, int $amount, bool $makeAdmin = false): array
    {
        $user = User::create(['username' => $suffix . '-user', 'email' => strtolower($suffix) . '@example.test']);
        $order = Order::create(['order_id' => $suffix, 'user_id' => $user->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 1000]);
        $end = now()->addHours(2);
        BookingTable::create([
            'booking_id' => 'B-' . $suffix, 'order_id' => $order->order_id, 'table_number' => 1,
            'booking_date' => $end->toDateString(), 'start_time' => $end->copy()->subHour()->format('H:i:s'), 'end_time' => $end->format('H:i:s'),
            'B_payment_status' => 'paid', 'booking_status' => 'awaiting_review',
        ]);
        $transfer = BookingDeliveryTransfer::create([
            'order_id' => $order->order_id, 'requested_by' => $user->user_id, 'status' => 'awaiting_additional_payment',
            'address' => '10 Test Road', 'estimated_duration_minutes' => 25, 'shipping_fee' => 0,
            'packaging_fee' => 10000, 'packaging_payment_method' => 'vnpay', 'additional_payment_status' => 'pending',
            'deadline_at' => $end, 'requested_at' => now(),
        ]);
        $payment = BookingDeliveryTransferPayment::create([
            'transfer_id' => $transfer->transfer_id, 'payment_method' => 'vnpay', 'payment_type' => 'packaging_fee',
            'amount' => $amount, 'status' => 'pending', 'idempotency_key' => 'vnpay-test:' . $suffix,
            'txn_ref' => 'BDT-' . $transfer->transfer_id . '_' . time() . $suffix,
            'expires_at' => now()->addMinutes(15),
        ]);
        $admin = $makeAdmin ? User::create(['username' => $suffix . '-admin', 'email' => $suffix . '-admin@example.test', 'role' => 'admin']) : null;
        return [$transfer, $payment, $admin];
    }

    private function sendIpn(string $txnRef, int $providerAmount, string $responseCode = '00', string $transactionStatus = '00')
    {
        $query = $this->signedCallbackQuery($txnRef, $providerAmount, $responseCode, $transactionStatus);
        return $this->getJson('/api/vnpay/ipn?' . http_build_query($query));
    }

    private function signedCallbackQuery(string $txnRef, int $providerAmount, string $responseCode = '00', string $transactionStatus = '00'): array
    {
        $query = [
            'vnp_TxnRef' => $txnRef,
            'vnp_Amount' => (string) $providerAmount,
            'vnp_TmnCode' => 'TESTCODE',
            'vnp_OrderInfo' => 'Phi phat sinh chuyen giao booking ' . (preg_match('/^BDT-(\d+)_/', $txnRef, $m) ? $m[1] : '0'),
            'vnp_ResponseCode' => $responseCode,
            'vnp_TransactionStatus' => $transactionStatus,
            'vnp_TransactionNo' => 'PROVIDER-' . substr(hash('sha256', $txnRef . $responseCode), 0, 12),
            'vnp_PayDate' => now()->format('YmdHis'),
        ];
        ksort($query);
        $parts = [];
        foreach ($query as $key => $value) $parts[] = urlencode($key) . '=' . urlencode($value);
        $query['vnp_SecureHash'] = hash_hmac('sha512', implode('&', $parts), 'transfer-test-secret');
        config(['vnpay.tmn_code' => 'TESTCODE', 'vnpay.hash_secret' => 'transfer-test-secret']);
        return $query;
    }
}
