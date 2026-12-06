<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VnpayLocalReturnSettlementTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_local_return_settles_order_once_and_duplicate_ipn_is_idempotent(): void
    {
        $this->enableLocalSettlement();
        [$order] = $this->pendingDelivery('LOCAL-RETURN-1');
        $callback = $this->signedPaymentCallback($order->order_id, 3000000);

        $this->get('/vnpay/return?' . http_build_query($callback))->assertRedirect();
        $this->assertSame('paid', $order->delivery()->value('D_payment_status'));
        $this->assertDatabaseCount('bills', 1);
        $this->assertSame(1, (int) $order->user->statistics()->value('total_orders'));

        $this->getJson('/api/vnpay/ipn?' . http_build_query($callback))
            ->assertOk()->assertJsonPath('RspCode', '02');
        $this->assertDatabaseCount('bills', 1);
        $this->assertSame(1, (int) $order->user->statistics()->value('total_orders'));
    }

    public function test_return_rejects_invalid_signature_wrong_amount_and_non_local_settlement_flag(): void
    {
        $this->enableLocalSettlement();
        [$badSignatureOrder] = $this->pendingDelivery('LRBAD1');
        $badSignature = $this->signedPaymentCallback($badSignatureOrder->order_id, 3000000);
        $badSignature['vnp_SecureHash'] = str_repeat('0', 128);
        $this->get('/vnpay/return?' . http_build_query($badSignature))->assertRedirect();
        $this->assertSame('unpaid', $badSignatureOrder->delivery()->value('D_payment_status'));

        [$wrongAmountOrder] = $this->pendingDelivery('LRWRONG2');
        $wrongAmount = $this->signedPaymentCallback($wrongAmountOrder->order_id, 2500000);
        $this->get('/vnpay/return?' . http_build_query($wrongAmount))->assertRedirect();
        $this->assertSame('unpaid', $wrongAmountOrder->delivery()->value('D_payment_status'));
        $this->assertDatabaseCount('bills', 0);

        [$wrongMerchantOrder] = $this->pendingDelivery('LRMERCHANT4');
        $wrongMerchant = $this->signedPaymentCallback($wrongMerchantOrder->order_id, 3000000, 'OTHER');
        $this->get('/vnpay/return?' . http_build_query($wrongMerchant))->assertRedirect();
        $this->assertSame('unpaid', $wrongMerchantOrder->delivery()->value('D_payment_status'));
        $this->assertDatabaseCount('bills', 0);

        [$disabledOrder] = $this->pendingDelivery('LRDISABLED3');
        config(['vnpay.local_return_settlement' => false]);
        $disabled = $this->signedPaymentCallback($disabledOrder->order_id, 3000000);
        $this->get('/vnpay/return?' . http_build_query($disabled))->assertRedirect();
        $this->assertSame('unpaid', $disabledOrder->delivery()->value('D_payment_status'));
        $this->assertDatabaseCount('bills', 0);
    }

    private function enableLocalSettlement(): void
    {
        config([
            'app.env' => 'local',
            'app.frontend_url' => 'http://localhost:8000',
            'vnpay.local_return_settlement' => true,
            'vnpay.tmn_code' => 'TESTCODE',
            'vnpay.hash_secret' => 'local-return-test-secret',
        ]);
    }

    private function pendingDelivery(string $orderId): array
    {
        $user = User::create(['username' => $orderId, 'email' => strtolower($orderId) . '@example.test']);
        $order = Order::create([
            'order_id' => $orderId,
            'user_id' => $user->user_id,
            'order_type' => 'delivery',
            'subtotal_price' => 30000,
        ]);
        Delivery::create([
            'delivery_id' => 'D-' . substr(md5($orderId), 0, 12),
            'order_id' => $orderId,
            'address' => 'Local demo test address',
            'D_payment_status' => 'unpaid',
            'delivery_status' => 'waiting_payment',
        ]);
        return [$order, $user];
    }

    private function signedPaymentCallback(string $orderId, int $providerAmount, string $tmnCode = 'TESTCODE'): array
    {
        $data = [
            'vnp_Amount' => (string) $providerAmount,
            'vnp_Command' => 'pay',
            'vnp_OrderInfo' => 'Thanh toan don hang ' . $orderId,
            'vnp_PayDate' => now()->format('YmdHis'),
            'vnp_ResponseCode' => '00',
            'vnp_TmnCode' => $tmnCode,
            'vnp_TransactionNo' => '123456789',
            'vnp_TransactionStatus' => '00',
            'vnp_TxnRef' => $orderId . '_' . time(),
        ];
        ksort($data);
        $parts = [];
        foreach ($data as $key => $value) $parts[] = urlencode($key) . '=' . urlencode($value);
        $data['vnp_SecureHash'] = hash_hmac('sha512', implode('&', $parts), 'local-return-test-secret');
        return $data;
    }
}
