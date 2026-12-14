<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BookingTable;
use App\Models\Dish;
use App\Models\DishType;
use App\Models\DishRecipeVersion;
use App\Models\Delivery;
use App\Models\Ingredient;
use App\Models\IngredientReservation;
use App\Models\IngredientStockTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RefundRequest;
use App\Models\Statistics;
use App\Models\User;
use App\Mail\OrderNotificationMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class VnpayRefundPendingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_legacy_refund_checkout_url_is_disabled_for_demo(): void
    {
        $user = User::create(['username' => 'refund-url-user', 'email' => 'refund-url-user@example.test']);
        \Laravel\Sanctum\Sanctum::actingAs($user);

        $this->postJson('/api/vnpay/create-refund-url', ['order_id' => 'any-order'])
            ->assertNotFound()
            ->assertJsonMissingPath('payment_url');
    }

    public function test_legacy_refund_callback_does_not_claim_transfer_or_change_the_refund_queue(): void
    {
        [$order, $user, $bill] = $this->makeRefundPendingOrder('REFUND-SHORTAGE-1');
        $user->cancel_attempts_left = 2;
        $user->attempts_week_start = now()->startOfWeek()->toDateString();
        $user->refund_pending_order_id = $order->order_id;
        $user->refund_pending_until = now()->addMinutes(10);
        $user->save();

        $this->signedRefundIpn($order->order_id)->assertOk()->assertJsonPath('RspCode', '00');
        $this->assertSame(2, (int) $user->fresh()->cancel_attempts_left);
        $this->assertSame(0, (int) $user->statistics()->value('total_orders'));
        $this->assertSame($order->order_id, $user->fresh()->refund_pending_order_id);
        $this->assertNull($bill->fresh()->payment_confirmed_at);
        $this->assertSame('refund_pending', $order->delivery()->value('D_payment_status'));

        // Duplicate legacy callbacks remain acknowledgements only and have no side effects.
        $this->signedRefundIpn($order->order_id)->assertOk()->assertJsonPath('RspCode', '00');
        $this->assertSame(2, (int) $user->fresh()->cancel_attempts_left);
    }

    public function test_successful_payment_waits_for_admin_without_reserving_ingredients(): void
    {
        $user = User::factory()->create();
        $order = Order::create(['order_id' => 'PAID-NO-HOLD', 'user_id' => $user->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $type = DishType::create(['type_name' => 'Payment hold timing', 'supports_tiered_portions' => false]);
        $dish = Dish::create(['dish_name' => 'Payment rice', 'image_url' => '00.jpg', 'type_id' => $type->type_id, 'price' => 1000]);
        $ingredient = Ingredient::create([
            'ingredient_key' => 'payment-hold-rice', 'ingredient_name' => 'Rice', 'ingredient_name_vi' => 'Gạo',
            'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg',
            'purchase_to_stock_factor' => 1000, 'preparation_basis' => 'input_weight',
        ]);
        $this->publishFixtureRecipe($dish, $ingredient);
        app(\App\Services\InventoryLedgerService::class)->receivePurchase($ingredient->ingredient_id, 1, 'kg', 20000, null);
        OrderItem::create(['order_id' => $order->order_id, 'dish_id' => $dish->dish_id, 'quantity' => 1, 'unit_price' => 1000,
            'ingredient_quantities_snapshot' => [['ingredient_id' => $ingredient->ingredient_id, 'ingredient_name' => 'Rice', 'quantity' => 100, 'unit' => 'g']]]);
        $delivery = Delivery::create(['delivery_id' => 'D-PAID-NO-HOLD', 'order_id' => $order->order_id, 'address' => 'Test address',
            'D_payment_status' => 'unpaid', 'delivery_status' => 'waiting_payment', 'estimated_duration_minutes' => 20]);
        $this->signedPaymentIpn($order->order_id)->assertOk()->assertJsonPath('RspCode', '00');
        $this->assertSame('waiting_approval', $delivery->fresh()->delivery_status);
        $this->assertSame('paid', $delivery->fresh()->D_payment_status);
        $this->assertFalse(\App\Models\IngredientReservation::where('order_id', $order->order_id)->exists());
        $this->assertNull($order->fresh()->stock_deducted_at);
        $this->assertSame('1000.000', \App\Models\IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->value('quantity_left'));
    }

    public function test_successful_charge_with_shortage_creates_one_refund_queue_item_without_paid_benefits(): void
    {
        $user = User::create(['username' => 'shortage-customer', 'email' => 'shortage-customer@example.test']);
        $order = Order::create(['order_id' => 'SHORTAGE-CHARGE-1', 'user_id' => $user->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $type = DishType::create(['type_name' => 'shortage-type', 'supports_tiered_portions' => false]);
        $dish = Dish::create(['dish_name' => 'Shortage dish', 'image_url' => '00.jpg', 'type_id' => $type->type_id, 'price' => 1000]);
        $ingredient = Ingredient::create([
            'ingredient_key' => 'shortage-ingredient', 'ingredient_name' => 'Test flour', 'ingredient_name_vi' => 'Bột thử',
            'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000,
            'preparation_basis' => 'input_weight',
        ]);
        $this->publishFixtureRecipe($dish, $ingredient);
        OrderItem::create([
            'order_id' => $order->order_id, 'dish_id' => $dish->dish_id, 'quantity' => 2, 'unit_price' => 500,
            'ingredient_quantities_snapshot' => [['ingredient_id' => $ingredient->ingredient_id, 'ingredient_name' => 'Test flour', 'quantity' => 100, 'unit' => 'g']],
        ]);
        Delivery::create([
            'delivery_id' => 'SHORTAGE-DELIVERY', 'order_id' => $order->order_id, 'address' => 'Test address',
            'D_payment_status' => 'unpaid', 'delivery_status' => 'waiting_payment', 'estimated_duration_minutes' => 20,
        ]);

        $this->signedPaymentIpn($order->order_id)->assertOk()->assertJsonPath('RspCode', '00');

        $bill = Bill::where('order_id', $order->order_id)->firstOrFail();
        $request = RefundRequest::where('order_id', $order->order_id)->firstOrFail();
        $this->assertSame('vnpay', $bill->payment_method);
        $this->assertNull($bill->payment_confirmed_at);
        $this->assertSame('refund_pending', $order->delivery()->value('D_payment_status'));
        $this->assertSame('pending', $request->status);
        $this->assertFalse((bool) $request->customer_cancelled);
        $this->assertSame('Nguyên liệu đã duyệt không đủ sau khi thanh toán.', $request->request_reason);
        $this->assertNotNull($bill->vnp_transaction_no);
        $this->assertSame(0, IngredientReservation::where('order_id', $order->order_id)->count());
        $this->assertSame(0, IngredientStockTransaction::where('order_id', $order->order_id)->count());
        $this->assertSame(0, (int) $user->statistics()->value('total_orders'));

        $this->signedPaymentIpn($order->order_id)->assertOk()->assertJsonPath('RspCode', '02');
        $this->assertSame(1, RefundRequest::where('order_id', $order->order_id)->count());
    }

    public function test_vnpay_booking_callback_rejects_arrival_without_dynamic_preparation_window(): void
    {
        \Carbon\Carbon::setTestNow(now()->setTime(10, 0));
        $user = User::create(['username' => 'late-booking-customer', 'email' => 'late-booking-customer@example.test']);
        $order = Order::create(['order_id' => 'LATE-BOOKING-VNP', 'user_id' => $user->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 1000]);
        $type = DishType::create(['type_name' => 'late-booking-type', 'supports_tiered_portions' => false]);
        $dish = Dish::create(['dish_name' => 'Late booking dish', 'image_url' => '00.jpg', 'type_id' => $type->type_id, 'price' => 50]);
        $ingredient = Ingredient::create([
            'ingredient_key' => 'late-booking-ingredient', 'ingredient_name' => 'Test flour', 'ingredient_name_vi' => 'Bột thử',
            'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000,
            'preparation_basis' => 'input_weight',
        ]);
        $this->publishFixtureRecipe($dish, $ingredient);
        OrderItem::create(['order_id' => $order->order_id, 'dish_id' => $dish->dish_id, 'quantity' => 20, 'unit_price' => 50]);
        $arrival = now()->addHour();
        BookingTable::create([
            'booking_id' => 'LATE-BOOKING-ROW', 'order_id' => $order->order_id, 'table_number' => 1,
            'booking_date' => $arrival->toDateString(), 'start_time' => $arrival->format('H:i:s'), 'end_time' => $arrival->copy()->addMinutes(90)->format('H:i:s'),
            'B_payment_status' => 'unpaid', 'booking_status' => 'waiting_payment',
        ]);

        $this->signedPaymentIpn($order->order_id)->assertOk()->assertJsonPath('RspCode', '00');

        $bill = Bill::where('order_id', $order->order_id)->firstOrFail();
        $this->assertSame('vnpay', $bill->payment_method);
        $this->assertNull($bill->payment_confirmed_at);
        $this->assertDatabaseHas('booking_tables', ['order_id' => $order->order_id, 'booking_status' => 'Rejected', 'B_payment_status' => 'refund_pending']);
        $this->assertDatabaseHas('refund_requests', ['order_id' => $order->order_id, 'status' => 'pending', 'request_reason' => 'Món đặt trước không còn đủ thời gian chuẩn bị trước giờ khách đến.']);
        $this->assertSame(0, IngredientReservation::where('order_id', $order->order_id)->count());

        $this->signedPaymentIpn($order->order_id)->assertOk()->assertJsonPath('RspCode', '02');
        $this->assertSame(1, RefundRequest::where('order_id', $order->order_id)->count());
    }

    public function test_vnpay_success_callback_enters_refund_pending_if_recipe_is_unpublished_after_payment_url(): void
    {
        $user = User::create(['username' => 'recipe-race-customer', 'email' => 'recipe-race@example.test']);
        $order = Order::create(['order_id' => 'RECIPE-RACE-1', 'user_id' => $user->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $type = DishType::create(['type_name' => 'recipe-race-type', 'supports_tiered_portions' => false]);
        $dish = Dish::create(['dish_name' => 'Race dish', 'image_url' => '00.jpg', 'type_id' => $type->type_id, 'price' => 1000, 'is_active' => true]);
        $ingredient = Ingredient::create([
            'ingredient_key' => 'recipe-race-ingredient', 'ingredient_name' => 'Test flour', 'ingredient_name_vi' => 'Bột thử',
            'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000,
            'preparation_basis' => 'input_weight',
        ]);
        $this->publishFixtureRecipe($dish, $ingredient);
        app(\App\Services\InventoryLedgerService::class)->receivePurchase($ingredient->ingredient_id, 1, 'kg', 10000, null);
        OrderItem::create([
            'order_id' => $order->order_id, 'dish_id' => $dish->dish_id, 'quantity' => 1, 'unit_price' => 1000,
            'ingredient_quantities_snapshot' => [['ingredient_id' => $ingredient->ingredient_id, 'name' => 'Test flour', 'quantity' => 50, 'unit' => 'g']],
        ]);
        Delivery::create([
            'delivery_id' => 'RECIPE-RACE-D', 'order_id' => $order->order_id, 'address' => 'Test address',
            'D_payment_status' => 'unpaid', 'delivery_status' => 'waiting_payment',
        ]);
        \Laravel\Sanctum\Sanctum::actingAs($user);
        $paymentUrl = $this->postJson('/api/vnpay/create-payment-url', ['order_id' => $order->order_id])
            ->assertOk()->assertJsonStructure(['payment_url'])->json('payment_url');
        parse_str((string) parse_url($paymentUrl, PHP_URL_QUERY), $paymentParams);
        $this->assertSame(
            \Illuminate\Support\Carbon::createFromTimestamp(
                (int) substr((string) $paymentParams['vnp_TxnRef'], strrpos((string) $paymentParams['vnp_TxnRef'], '_') + 1),
                config('app.timezone')
            )->format('YmdHis'),
            $paymentParams['vnp_CreateDate']
        );

        // Simulate the dish being hidden after the external payment link was created.
        $dish->update(['is_active' => false]);
        $this->signedPaymentIpn($order->order_id)->assertOk()->assertJsonPath('RspCode', '00');

        $this->assertSame('refund_pending', $order->delivery()->value('D_payment_status'));
        $this->assertDatabaseHas('refund_requests', [
            'order_id' => $order->order_id, 'refund_method' => 'vnpay', 'status' => 'pending',
            'request_reason' => 'Món không còn phiên bản công thức được duyệt và công bố để bán.',
        ]);
        $this->assertNull(Bill::where('order_id', $order->order_id)->value('payment_confirmed_at'));
        $this->assertSame(0, IngredientReservation::where('order_id', $order->order_id)->count());
        $this->signedPaymentIpn($order->order_id)->assertOk()->assertJsonPath('RspCode', '02');
        $this->assertSame(1, RefundRequest::where('order_id', $order->order_id)->count());
    }

    public function test_vnpay_refund_cannot_be_marked_complete_without_provider_confirmation(): void
    {
        [$order, $user, $bill] = $this->makeRefundPendingOrder('REFUND-REJECTED-1');
        $user->cancel_attempts_left = 2;
        $user->attempts_week_start = now()->startOfWeek()->toDateString();
        $user->save();
        $bill->payment_confirmed_at = now()->subMinutes(5);
        $bill->save();
        Statistics::where('user_id', $user->user_id)->update([
            'total_orders' => 1, 'booking_orders' => 0,
            'delivery_orders' => 1, 'total_spent' => 1000,
        ]);

        $refund = RefundRequest::create([
            'order_id' => $order->order_id, 'user_id' => $user->user_id, 'refund_method' => 'vnpay',
            'status' => 'pending', 'amount' => 1000, 'customer_cancelled' => false,
            'source_payment_method' => 'vnpay', 'idempotency_key' => 'manual-refund:' . $order->order_id,
            'requested_by' => $user->user_id, 'requested_at' => now(),
            'request_reason' => 'Order rejected after payment.',
        ]);
        $admin = User::create(['username' => 'refund-manual-admin', 'email' => 'refund-manual-admin@example.test', 'role' => 'admin']);
        \Laravel\Sanctum\Sanctum::actingAs($admin);
        $this->postJson('/api/admin/refunds/' . $refund->refund_request_id . '/complete')->assertStatus(503)
            ->assertJsonPath('code', 'vnpay_refund_configuration_incomplete');
        $this->assertSame(2, (int) $user->fresh()->cancel_attempts_left);
        $this->assertSame(1, (int) $user->statistics()->value('total_orders'));
        $this->assertSame('refund_pending', $order->delivery()->value('D_payment_status'));

        $this->postJson('/api/admin/refunds/' . $refund->refund_request_id . '/complete')->assertStatus(409)
            ->assertJsonPath('code', 'vnpay_refund_reconciliation_required');
        $this->assertSame(2, (int) $user->fresh()->cancel_attempts_left);
    }

    public function test_customer_cancel_consumes_one_attempt_after_confirmed_refund_only(): void
    {
        [$order, $user, $bill] = $this->makeRefundPendingOrder('REF-CUSTOMER-1');
        $user->cancel_attempts_left = 2;
        $user->attempts_week_start = now()->startOfWeek()->toDateString();
        $user->refund_pending_order_id = $order->order_id;
        $user->refund_pending_until = now()->addMinutes(10);
        $user->save();
        $bill->payment_confirmed_at = now()->subMinutes(5);
        $bill->vnp_txn_ref = $order->order_id . '_1234567890';
        $bill->vnp_transaction_no = '12345';
        $bill->vnp_paid_at = now()->subMinutes(5);
        $bill->save();
        $order->delivery()->update([
            'delivery_status' => 'scheduled', 'D_payment_status' => 'paid',
            'preparation_estimated_at' => now()->addMinutes(30), 'cooking_at' => now()->addMinutes(30),
        ]);
        Statistics::where('user_id', $user->user_id)->update([
            'total_orders' => 1, 'booking_orders' => 0,
            'delivery_orders' => 1, 'total_spent' => 1000,
        ]);

        $admin = User::create(['username' => 'refund-customer-admin', 'email' => 'refund-customer-admin@example.test', 'role' => 'admin']);
        \Laravel\Sanctum\Sanctum::actingAs($user);
        $response = $this->postJson('/api/orders/' . $order->order_id . '/refund-request', [
            'request_reason' => 'Cannot attend', 'bank_account_number' => '1234567890',
            'bank_name' => 'Test Bank', 'account_holder_name' => 'Test Customer',
        ])
            ->assertOk()->assertJsonPath('data.status', 'cancellation_pending');
        $refundId = $response->json('data.refund_request_id');
        $this->assertDatabaseHas('deliveries', ['order_id' => $order->order_id, 'delivery_status' => 'cancellation_pending', 'D_payment_status' => 'paid']);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $admin->user_id, 'type' => 'cancellation_request']);
        $this->assertSame(2, (int) $user->fresh()->cancel_attempts_left);
        \Laravel\Sanctum\Sanctum::actingAs($admin);
        $this->postJson('/api/admin/refunds/' . $refundId . '/approve-cancellation')->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertDatabaseHas('deliveries', ['order_id' => $order->order_id, 'delivery_status' => 'cancelled', 'D_payment_status' => 'refund_pending']);
        $secret = 'customer-cancel-refund-secret';
        $payload = $this->signedVnpayRefundResponse($order->order_id, $bill->vnp_txn_ref, $secret);
        Http::fake(['https://vnpay.test/*' => Http::response($payload, 200)]);
        config(['vnpay.tmn_code' => 'TESTCODE', 'vnpay.hash_secret' => $secret,
            'vnpay.api_url' => 'https://vnpay.test/merchant/refund', 'vnpay.api_ip' => '192.0.2.20']);
        $this->postJson('/api/admin/refunds/' . $refundId . '/complete')->assertOk()
            ->assertJsonPath('data.status', 'refunded');
        $this->assertDatabaseHas('deliveries', ['order_id' => $order->order_id, 'delivery_status' => 'cancelled', 'D_payment_status' => 'refunded']);
        Http::assertSentCount(1);
        \Laravel\Sanctum\Sanctum::actingAs($user);
        $this->postJson('/api/refunds/' . $refundId . '/received')->assertOk()->assertJsonPath('data.status', 'refund_received');
        $this->assertSame(1, (int) $user->fresh()->cancel_attempts_left);
        $this->assertNull($user->fresh()->refund_pending_order_id);
        $this->assertSame(1, \App\Models\OrderWorkflowEvent::where('order_id', $order->order_id)->where('action', 'customer_confirmed_refund_received')->count());
    }

    public function test_refund_is_recorded_only_after_a_valid_signed_vnpay_response(): void
    {
        [$order, $user, $bill] = $this->makeRefundPendingOrder('REF-SIGNED-1');
        $bill->vnp_txn_ref = $order->order_id . '_1234567890';
        $bill->vnp_transaction_no = '12345';
        $bill->vnp_paid_at = now()->subMinutes(10);
        $bill->payment_confirmed_at = now()->subMinutes(10);
        $bill->save();
        $user->forceFill([
            'cancel_attempts_left' => 2, 'attempts_week_start' => now()->startOfWeek()->toDateString(),
            'refund_pending_order_id' => $order->order_id, 'refund_pending_until' => now()->addDays(10),
        ])->save();
        Statistics::where('user_id', $user->user_id)->update(['total_orders' => 1, 'delivery_orders' => 1, 'total_spent' => 1000]);
        $refund = RefundRequest::create([
            'order_id' => $order->order_id, 'user_id' => $user->user_id, 'refund_method' => 'vnpay',
            'status' => 'pending', 'amount' => 1000, 'customer_cancelled' => true,
            'source_payment_method' => 'vnpay', 'idempotency_key' => 'signed-refund:' . $order->order_id,
            'requested_by' => $user->user_id, 'requested_at' => now(), 'request_reason' => 'Customer cancelled.',
        ]);
        $secret = 'test-refund-signing-key';
        $payload = $this->signedVnpayRefundResponse($order->order_id, $bill->vnp_txn_ref, $secret);
        Http::fake(function ($request) use ($payload, $secret) {
            $this->assertSame('refund', $request['vnp_Command']);
            $this->assertSame('02', $request['vnp_TransactionType']);
            $this->assertSame('100000', $request['vnp_Amount']);
            $this->assertSame(
                \Illuminate\Support\Carbon::createFromTimestamp(1234567890, config('app.timezone'))->format('YmdHis'),
                $request['vnp_TransactionDate']
            );
            $this->assertMatchesRegularExpression('/^[A-F0-9]{32}$/', $request['vnp_RequestId']);
            $this->assertNotSame($request['vnp_TxnRef'], $request['vnp_RequestId']);
            $this->assertNotSame('', $request['vnp_SecureHash']);
            return Http::response($payload, 200);
        });
        Mail::fake();
        \App\Models\UserNotificationPreference::create([
            'user_id' => $user->user_id, 'type' => 'refund_update', 'email_enabled' => true,
        ]);
        config(['vnpay.tmn_code' => 'TESTCODE', 'vnpay.hash_secret' => $secret,
            'vnpay.api_url' => 'https://vnpay.test/merchant/refund', 'vnpay.api_ip' => '192.0.2.20']);
        $admin = User::create(['username' => 'signed-refund-admin', 'email' => 'signed-refund-admin@example.test', 'role' => 'admin']);
        \Laravel\Sanctum\Sanctum::actingAs($admin);

        $this->postJson('/api/admin/refunds/' . $refund->refund_request_id . '/complete')->assertOk()
            ->assertJsonPath('data.status', 'refunded');

        Http::assertSentCount(1);
        $this->assertSame('refunded', $refund->fresh()->status);
        $this->assertSame('998877', $refund->fresh()->payment_reference);
        $this->assertSame('refunded', $order->delivery()->value('D_payment_status'));
        $this->assertSame(1, (int) $user->fresh()->cancel_attempts_left);
        $this->assertNull($user->fresh()->refund_pending_order_id);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $user->user_id, 'type' => 'refund_update']);
        Mail::assertSent(OrderNotificationMail::class);
    }

    public function test_invalid_vnpay_refund_signature_keeps_request_in_processing(): void
    {
        [$order, $user, $bill] = $this->makeRefundPendingOrder('REF-BAD-SIGNATURE-1');
        $bill->vnp_txn_ref = $order->order_id . '_1234567890';
        $bill->vnp_transaction_no = '12345';
        $bill->vnp_paid_at = now()->subMinutes(10);
        $bill->payment_confirmed_at = now()->subMinutes(10);
        $bill->save();
        $refund = RefundRequest::create([
            'order_id' => $order->order_id, 'user_id' => $user->user_id, 'refund_method' => 'vnpay',
            'status' => 'pending', 'amount' => 1000, 'customer_cancelled' => false,
            'source_payment_method' => 'vnpay', 'idempotency_key' => 'bad-signature-refund:' . $order->order_id,
            'requested_by' => $user->user_id, 'requested_at' => now(),
        ]);
        $secret = 'test-refund-signing-key';
        $payload = $this->signedVnpayRefundResponse($order->order_id, $bill->vnp_txn_ref, $secret);
        $payload['vnp_TransactionStatus'] = '09'; // tamper after signing
        Http::fake(['https://vnpay.test/*' => Http::response($payload, 200)]);
        config(['vnpay.tmn_code' => 'TESTCODE', 'vnpay.hash_secret' => $secret,
            'vnpay.api_url' => 'https://vnpay.test/merchant/refund', 'vnpay.api_ip' => '192.0.2.20']);
        $admin = User::create(['username' => 'bad-signature-admin', 'email' => 'bad-signature-admin@example.test', 'role' => 'admin']);
        \Laravel\Sanctum\Sanctum::actingAs($admin);

        $this->postJson('/api/admin/refunds/' . $refund->refund_request_id . '/complete')->assertStatus(503)
            ->assertJsonPath('code', 'vnpay_refund_response_unverified');

        $this->assertSame('processing', $refund->fresh()->status);
        $this->assertSame('refund_pending', $order->delivery()->value('D_payment_status'));
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $user->user_id, 'type' => 'refund_update']);
        $this->postJson('/api/admin/refunds/' . $refund->refund_request_id . '/complete')->assertStatus(409)
            ->assertJsonPath('code', 'vnpay_refund_reconciliation_required');
        Http::assertSentCount(1);
    }

    public function test_checkout_accepts_only_vnpay_and_legacy_wallet_routes_are_not_available(): void
    {
        $user = User::create(['username' => 'payment-only-vnpay', 'email' => 'payment-only-vnpay@example.test', 'tele_number' => '0900000000']);
        $type = DishType::create(['type_name' => 'payment-only-type', 'supports_tiered_portions' => false]);
        $dish = Dish::create(['dish_name' => 'Payment-only dish', 'image_url' => '00.jpg', 'type_id' => $type->type_id, 'price' => 1000]);
        $ingredient = Ingredient::create([
            'ingredient_key' => 'payment-only-ingredient', 'ingredient_name' => 'Test ingredient', 'ingredient_name_vi' => 'Nguyên liệu thử',
            'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000,
            'preparation_basis' => 'input_weight',
        ]);
        $this->publishFixtureRecipe($dish, $ingredient);
        \Laravel\Sanctum\Sanctum::actingAs($user);

        $this->postJson('/api/orders', [
            'order_type' => 'delivery', 'payment_method' => 'wallet', 'items' => [['dish_id' => $dish->dish_id, 'quantity' => 1]],
            'delivery' => ['address' => 'Test address'],
        ])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->postJson('/api/orders/any-order/pay-with-points')->assertNotFound();
        $this->postJson('/api/orders/any-order/pay-with-wallet')->assertNotFound();
        $this->postJson('/api/wallet/refund-request')->assertNotFound();
    }

    public function test_already_paid_or_unsupported_legacy_bill_cannot_be_charged_again_through_vnpay(): void
    {
        foreach ([
            ['vnpay', 'PAID', true, 'ORDER_ALREADY_PAID'],
            ['wallet', 'LEGACY-W', false, 'LEGACY_PAYMENT_METHOD'],
            ['legacy_reward', 'LEGACY-R', false, 'LEGACY_PAYMENT_METHOD'],
        ] as [$method, $suffix, $confirmed, $expectedCode]) {
            $user = User::create(['username' => 'recharge-' . strtolower($suffix), 'email' => strtolower($suffix) . '@example.test']);
            $order = Order::create([
                'order_id' => 'RECHARGE-' . $suffix, 'user_id' => $user->user_id,
                'order_type' => 'delivery', 'subtotal_price' => 1000,
            ]);
            Bill::create([
                'bill_id' => 'B-RECHARGE-' . $suffix, 'order_id' => $order->order_id,
                'user_id' => $user->user_id, 'total_price' => 1000,
                'payment_method' => $method, 'payment_confirmed_at' => $confirmed ? now() : null,
            ]);
            \Laravel\Sanctum\Sanctum::actingAs($user);
            $this->postJson('/api/vnpay/create-payment-url', ['order_id' => $order->order_id])
                ->assertStatus(409)->assertJsonPath('code', $expectedCode)
                ->assertJsonMissingPath('payment_url');
        }
    }

    private function makeRefundPendingOrder(string $orderId): array
    {
        $user = User::create(['username' => $orderId, 'email' => $orderId . '@example.test']);
        $order = Order::create([
            'order_id' => $orderId, 'user_id' => $user->user_id,
            'order_type' => 'delivery', 'subtotal_price' => 1000,
        ]);
        Delivery::create([
            'delivery_id' => 'D-' . substr(md5($orderId), 0, 12),
            'order_id' => $orderId, 'address' => 'Test address',
            'delivery_status' => 'cancelled', 'D_payment_status' => 'refund_pending',
        ]);
        $bill = Bill::create([
            'bill_id' => 'B-' . substr(md5($orderId), 0, 12), 'order_id' => $orderId,
            'user_id' => $user->user_id, 'total_price' => 1000, 'payment_method' => 'vnpay',
        ]);
        Statistics::create(['user_id' => $user->user_id]);

        return [$order->fresh(), $user->fresh(), $bill->fresh()];
    }

    private function signedRefundIpn(string $orderId)
    {
        $data = [
            'vnp_Amount' => '100000', 'vnp_Command' => 'pay', 'vnp_OrderInfo' => 'Hoan tien don hang ' . $orderId,
            'vnp_PayDate' => now()->format('YmdHis'), 'vnp_ResponseCode' => '00',
            'vnp_TmnCode' => 'TESTCODE', 'vnp_TransactionNo' => '12345',
            'vnp_TransactionStatus' => '00', 'vnp_TxnRef' => $orderId . '_123456',
        ];
        ksort($data);
        $parts = [];
        foreach ($data as $key => $value) $parts[] = urlencode($key) . '=' . urlencode($value);
        $data['vnp_SecureHash'] = hash_hmac('sha512', implode('&', $parts), 'test-signing-key');

        config(['vnpay.hash_secret' => 'test-signing-key', 'vnpay.tmn_code' => 'TESTCODE']);
        return $this->getJson('/api/vnpay/ipn?' . http_build_query($data));
    }

    private function signedVnpayRefundResponse(string $orderId, string $txnRef, string $secret): array
    {
        $payload = [
            'vnp_ResponseId' => 'RESP-REFUND-1', 'vnp_Command' => 'refund', 'vnp_ResponseCode' => '00',
            'vnp_Message' => 'Refund request accepted', 'vnp_TmnCode' => 'TESTCODE', 'vnp_TxnRef' => $txnRef,
            'vnp_Amount' => '100000', 'vnp_BankCode' => 'NCB', 'vnp_PayDate' => now()->format('YmdHis'),
            'vnp_TransactionNo' => '998877', 'vnp_TransactionType' => '02', 'vnp_TransactionStatus' => '06',
            'vnp_OrderInfo' => 'Refund order ' . $orderId,
        ];
        $payload['vnp_SecureHash'] = hash_hmac('sha512', implode('|', array_values($payload)), $secret);
        return $payload;
    }

    private function publishFixtureRecipe(Dish $dish, Ingredient $ingredient): void
    {
        DishRecipeVersion::create([
            'dish_id' => $dish->dish_id, 'version' => 1, 'status' => 'published',
            'snapshot' => ['ingredients' => [[
                'ingredient_id' => $ingredient->ingredient_id, 'role' => 'required_fixed',
                'quantities' => ['unit' => 'g', 'standard' => 50],
            ]]],
        ]);
    }

    private function signedPaymentIpn(string $orderId)
    {
        $data = [
            'vnp_Amount' => '100000', 'vnp_Command' => 'pay', 'vnp_OrderInfo' => 'Thanh toan don hang ' . $orderId,
            'vnp_PayDate' => now()->format('YmdHis'), 'vnp_ResponseCode' => '00',
            'vnp_TmnCode' => 'TESTCODE', 'vnp_TransactionNo' => 'CHARGE-12345',
            'vnp_TransactionStatus' => '00', 'vnp_TxnRef' => $orderId . '_' . now()->timestamp,
        ];
        ksort($data);
        $parts = [];
        foreach ($data as $key => $value) $parts[] = urlencode($key) . '=' . urlencode($value);
        $data['vnp_SecureHash'] = hash_hmac('sha512', implode('&', $parts), 'test-signing-key');
        config(['vnpay.hash_secret' => 'test-signing-key']);
        config(['vnpay.tmn_code' => 'TESTCODE']);
        return $this->getJson('/api/vnpay/ipn?' . http_build_query($data));
    }
}
