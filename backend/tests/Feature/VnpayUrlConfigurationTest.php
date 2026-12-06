<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VnpayUrlConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_link_signs_the_current_configured_callback_without_creating_a_payment(): void
    {
        $origin = 'https://current-demo.trycloudflare.com';
        config(['vnpay.return_url' => $origin . '/vnpay/return', 'vnpay.hash_secret' => 'test-signing-key',
            'vnpay.tmn_code' => 'TESTCODE', 'vnpay.url' => 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html']);
        $user = User::create(['username' => 'URL tester', 'email' => 'url-test@example.test']);
        Sanctum::actingAs($user);
        $order = Order::create(['order_id' => 'url-test-order', 'user_id' => $user->getKey(), 'order_type' => 'delivery', 'subtotal_price' => 30000]);
        $response = $this->postJson('/api/vnpay/create-payment-url', ['order_id' => $order->getKey()])->assertOk();
        parse_str(parse_url($response->json('payment_url'), PHP_URL_QUERY), $query);
        $this->assertSame($origin . '/vnpay/return', $query['vnp_ReturnUrl']);
        $signature = $query['vnp_SecureHash'];
        unset($query['vnp_SecureHash']);
        ksort($query);
        $this->assertSame(hash_hmac('sha512', http_build_query($query), 'test-signing-key'), $signature);
        $this->assertDatabaseCount('bills', 0);
    }

    public function test_payment_and_refund_results_redirect_to_the_current_frontend_origin(): void
    {
        config(['app.frontend_url' => 'https://current-demo.trycloudflare.com', 'vnpay.hash_secret' => 'test-signing-key']);
        foreach (['Thanh toan' => '/payment-result', 'Hoan tien' => '/profile/refunds'] as $info => $path) {
            $response = $this->get('/vnpay/return?' . http_build_query(['vnp_OrderInfo' => $info, 'vnp_ResponseCode' => '24']))->assertRedirect();
            $location = $response->headers->get('Location');
            $this->assertSame('current-demo.trycloudflare.com', parse_url($location, PHP_URL_HOST));
            $this->assertSame($path, parse_url($location, PHP_URL_PATH));
        }
        $this->assertDatabaseCount('bills', 0);
    }

    public function test_legacy_vnpay_refund_redirect_leads_to_refund_tracking_without_claiming_completion(): void
    {
        config(['app.frontend_url' => 'https://current-demo.trycloudflare.com', 'vnpay.hash_secret' => 'test-signing-key']);
        $params = [
            'vnp_OrderInfo' => 'Hoan tien demo-order',
            'vnp_ResponseCode' => '00',
            'vnp_TransactionStatus' => '00',
            'vnp_TxnRef' => 'demo-order_123',
        ];
        ksort($params);
        $hashData = implode('&', array_map(fn ($key, $value) => urlencode($key) . '=' . urlencode($value), array_keys($params), array_values($params)));
        $params['vnp_SecureHash'] = hash_hmac('sha512', $hashData, 'test-signing-key');

        $response = $this->get('/vnpay/return?' . http_build_query($params))->assertRedirect();
        $this->assertSame('/profile/refunds', parse_url($response->headers->get('Location'), PHP_URL_PATH));
        $this->assertSame(0, \App\Models\RefundRequest::count());
        $this->assertDatabaseCount('bills', 0);
    }
}
