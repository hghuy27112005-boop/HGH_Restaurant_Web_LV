<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BookingDeliveryTransfer;
use App\Models\BookingTable;
use App\Models\Delivery;
use App\Models\Dish;
use App\Models\DishType;
use App\Models\Ingredient;
use App\Models\IngredientReservation;
use App\Models\IngredientStock;
use App\Models\IngredientStockTransaction;
use App\Models\KitchenOrderRun;
use App\Models\Order;
use App\Models\OrderWorkflowEvent;
use App\Models\OrderItem;
use App\Models\RefundRequest;
use App\Models\RestaurantTable;
use App\Models\Stock;
use App\Models\StockDocument;
use App\Models\TableType;
use App\Models\User;
use App\Models\UserOrderTaskPermission;
use App\Services\DeliveryDistanceService;
use App\Services\InventoryLedgerService;
use App\Services\VnpayRefundService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_delivery_schedule_uses_per_portion_preparation_estimate_and_rejects_too_early_time(): void
    {
        $now = now()->setTime(10, 0);
        $schedule = Delivery::previewSchedule(25, '11:00', $now, 40);
        $this->assertTrue($schedule['preferred_time_too_early']);
        $this->assertSame('11:05', Carbon::parse($schedule['earliest_arrival_at'])->format('H:i'));
        $this->assertSame('Estimated times only; actual preparation and delivery progress require staff confirmation.', $schedule['estimated_notice']);
        $order = new Order;
        $this->assertSame(20, Delivery::preparationMinutesForOrder($order));
    }

    public function test_common_schedule_formula_respects_opening_time_portions_route_and_closing_rollover(): void
    {
        $beforeOpening = Carbon::parse('2026-12-04 06:30:00');
        $atOpening = Carbon::parse('2026-12-04 07:00:00');
        $afterOpening = Carbon::parse('2026-12-04 07:10:00');

        $this->assertSame('2026-12-04 07:00', Delivery::earliestPreparationStartAt($beforeOpening)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-04 07:00', Delivery::earliestPreparationStartAt($atOpening)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-04 07:10', Delivery::earliestPreparationStartAt($afterOpening)->format('Y-m-d H:i'));

        // One portion = 30 minutes; three portions = 50 minutes.
        $this->assertSame('2026-12-04 07:30', Delivery::earliestBookingArrivalAt($beforeOpening, 30)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-04 07:50', Delivery::earliestBookingArrivalAt($atOpening, 50)->format('Y-m-d H:i'));
        $todayLate = Carbon::parse('2026-12-04 21:05:00');
        $this->assertSame('2026-12-04 21:35', Delivery::earliestBookingArrivalForDateAt($todayLate, '2026-12-04', 30)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-05 07:30', Delivery::earliestBookingArrivalForDateAt($todayLate, '2026-12-05', 30)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-04 08:35', Delivery::earliestArrivalAt($afterOpening, 35, 50)->format('Y-m-d H:i'));

        $afterClose = Carbon::parse('2026-12-04 22:01:00');
        $this->assertSame('2026-12-05 07:00', Delivery::earliestPreparationStartAt($afterClose)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-05 07:50', Delivery::earliestBookingArrivalAt($afterClose, 50)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-05 08:15', Delivery::earliestArrivalAt(Carbon::parse('2026-12-04 21:30'), 45, 30)->format('Y-m-d H:i'));
    }

    public function test_unscheduled_delivery_keeps_estimates_empty_and_appointment_keeps_its_schedule(): void
    {
        $latePayment = Carbon::parse('2026-12-04 08:37:12');
        $schedule = Delivery::previewSchedule(25, null, $latePayment, 30);

        $this->assertNull($schedule['cooking_at']);
        $this->assertNull($schedule['ship_at']);
        $this->assertNull($schedule['estimated_completion_at']);
        $this->assertSame('2026-12-04T09:33:00+07:00', $schedule['earliest_arrival_at']);
        $this->assertStringContainsString('Estimated times only', $schedule['estimated_notice']);

        $appointment = Delivery::previewSchedule(20, '21:00', Carbon::parse('2026-12-04 18:00'), 30);
        $this->assertSame('2026-12-04T20:10:00+07:00', $appointment['cooking_at']);
        $this->assertSame('2026-12-04T20:40:00+07:00', $appointment['ship_at']);
        $this->assertSame('2026-12-04T21:00:00+07:00', $appointment['estimated_completion_at']);
    }

    public function test_automatic_state_methods_do_not_mark_orders_as_physically_completed(): void
    {
        $delivery = new Delivery(['delivery_status' => 'shipping', 'D_payment_status' => 'paid', 'estimated_completion_at' => now()->subMinute()]);
        $delivery->setTable('deliveries');
        // Regression guard: compatibility jobs are intentional no-ops.
        Delivery::autoCompleteExpired();
        Delivery::autoStartReady();
        BookingTable::autoCompleteStarted();
        $this->assertSame('shipping', $delivery->delivery_status);
        $this->assertSame('paid', $delivery->D_payment_status);
    }

    public function test_automatic_reminders_only_flag_late_kitchen_work_without_changing_order_or_stock_state(): void
    {
        [$bookingOrder] = $this->orderWithReservedIngredient('AUTO-NOSHOW-1', 'booking_table');
        $booking = BookingTable::create([
            'booking_id' => 'AUTO-NOSHOW-B', 'order_id' => $bookingOrder->order_id,
            'table_number' => 1, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'scheduled', 'preparation_estimated_at' => now()->subHours(2),
        ]);
        $lateBookingOrder = Order::create(['order_id' => 'AUTO-LATE-BOOKING-1', 'user_id' => $bookingOrder->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 0]);
        $lateBooking = BookingTable::create([
            'booking_id' => 'AUTO-LATE-BOOKING-B', 'order_id' => $lateBookingOrder->order_id,
            'table_number' => 8, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'scheduled',
        ]);
        $reportedOnlyOrder = Order::create(['order_id' => 'AUTO-REPORTED-ONLY', 'user_id' => $bookingOrder->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 0]);
        $reportedOnly = BookingTable::create([
            'booking_id' => 'AUTO-REP-B', 'order_id' => $reportedOnlyOrder->order_id,
            'table_number' => 12, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'scheduled', 'customer_arrival_reported_at' => now()->subDay(),
        ]);
        $staffArrivalOnlyOrder = Order::create(['order_id' => 'AUTO-STAFF-ONLY', 'user_id' => $bookingOrder->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 0]);
        $staffArrivalOnly = BookingTable::create([
            'booking_id' => 'AUTO-STF-B', 'order_id' => $staffArrivalOnlyOrder->order_id,
            'table_number' => 13, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'scheduled', 'guest_arrived_at' => now()->subDay(),
        ]);
        [$prepDueOrder] = $this->orderWithReservedIngredient('AUTO-PREP-DUE', 'booking_table');
        $prepStart = now()->addHour();
        BookingTable::create([
            'booking_id' => 'AUTO-PREP-B', 'order_id' => $prepDueOrder->order_id,
            'table_number' => 14, 'booking_date' => today()->toDateString(), 'start_time' => $prepStart->format('H:i:s'), 'end_time' => $prepStart->copy()->addMinutes(90)->format('H:i:s'),
            'B_payment_status' => 'paid', 'booking_status' => 'scheduled', 'preparation_estimated_at' => now()->subMinute(),
        ]);
        [$deliveryOrder] = $this->orderWithReservedIngredient('AUTO-DELIVERY-1');
        $delivery = Delivery::create([
            'delivery_id' => 'AUTO-DELIVERY-D', 'order_id' => $deliveryOrder->order_id, 'address' => 'Test Road',
            'D_payment_status' => 'paid', 'delivery_status' => 'scheduled', 'preparation_estimated_at' => now()->subHours(2),
        ]);
        [$lateDeliveryOrder] = $this->orderWithReservedIngredient('AUTO-LATE-DELIVERY-1');
        $lateDelivery = Delivery::create([
            'delivery_id' => 'AUTO-LATE-DELIVERY-D', 'order_id' => $lateDeliveryOrder->order_id, 'address' => 'Late Road',
            'D_payment_status' => 'paid', 'delivery_status' => 'shipping', 'delivery_started_at' => now()->subHours(2),
            'estimated_completion_at' => now()->subHour(),
        ]);
        [$cookedBookingOrder] = $this->orderWithReservedIngredient('AUTO-COOKED-BOOKING', 'booking_table');
        $cookedBooking = BookingTable::create([
            'booking_id' => 'AUTO-CK-B', 'order_id' => $cookedBookingOrder->order_id,
            'table_number' => 9, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'preparing', 'preparation_started_at' => now()->subHours(3),
        ]);
        Stock::consumeReservationForOrder($cookedBookingOrder);
        User::create(['username' => 'automatic-reminder-admin', 'email' => 'automatic-reminder-admin@example.test', 'role' => 'admin']);

        Artisan::call('notifications:process-automatic');

        $this->assertSame('no_show', $booking->fresh()->booking_status);
        $this->assertNotNull($booking->fresh()->no_show_at);
        $this->assertNull($booking->fresh()->preparation_started_at);
        $this->assertSame('released', IngredientReservation::where('order_id', $bookingOrder->order_id)->value('status'));
        $this->assertSame('no_show', $cookedBooking->fresh()->booking_status);
        $this->assertSame('consumed', IngredientReservation::where('order_id', $cookedBookingOrder->order_id)->value('status'));
        $this->assertNotNull($cookedBookingOrder->fresh()->stock_deducted_at);
        $this->assertSame('scheduled', $delivery->fresh()->delivery_status);
        $this->assertNull($delivery->fresh()->preparation_started_at);
        $this->assertSame('active', IngredientReservation::where('order_id', $deliveryOrder->order_id)->value('status'));
        $this->assertDatabaseHas('user_notifications', ['type' => 'kitchen_prep_reminder']);
        $this->assertSame('no_show', $lateBooking->fresh()->booking_status);
        $this->assertSame('no_show', $reportedOnly->fresh()->booking_status);
        $this->assertSame('no_show', $staffArrivalOnly->fresh()->booking_status);
        $this->assertSame('shipping', $lateDelivery->fresh()->delivery_status);
        $this->assertSame('active', IngredientReservation::where('order_id', $lateDeliveryOrder->order_id)->value('status'));
        $this->assertDatabaseHas('order_workflow_events', ['order_id' => $lateBookingOrder->order_id, 'action' => 'automatic_no_show', 'to_state' => 'no_show']);
    }

    public function test_unpaid_order_cannot_be_accepted_by_staff_or_admin(): void
    {
        $staff = User::create(['username' => 'workflow-staff', 'email' => 'workflow-staff@example.test', 'role' => 'staff']);
        Sanctum::actingAs($staff);
        $this->postJson('/api/admin/deliveries/missing/workflow', ['action' => 'accept'])->assertForbidden();
    }

    public function test_booking_checkout_rejects_empty_cart_without_creating_order_booking_or_bill(): void
    {
        $customer = User::create([
            'username' => 'empty-booking-customer',
            'email' => 'empty-booking-customer@example.test',
            'tele_number' => '0900000099',
        ]);
        $tableType = TableType::create(['table_type_name' => 'Booking test', 'capacity' => 4]);
        RestaurantTable::create(['table_number' => 1, 'table_type_id' => $tableType->table_type_id, 'is_active' => true]);
        Sanctum::actingAs($customer);

        $this->postJson('/api/bills', [
            'order_type' => 'booking_table',
            'items' => [],
            'booking_table' => [
                'tables' => [1],
                'guest_count' => 2,
                'together' => true,
                'start_date' => today()->addDay()->toDateString(),
                'start_time' => '18:00',
                'end_time' => '19:00',
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('booking_tables', 0);
        $this->assertDatabaseCount('bills', 0);
    }

    public function test_booking_kitchen_acceptance_consumes_stock_and_prepared_state_waits_for_kitchen_completion(): void
    {
        Carbon::setTestNow('2026-12-04 06:50:00');
        [$order] = $this->orderWithReservedIngredient('BOOKING-0412261068', 'booking_table', reserve: false);
        $this->assertFalse(IngredientReservation::where('order_id', $order->order_id)->exists());
        Bill::create(['bill_id' => '0412261068', 'order_id' => $order->order_id, 'user_id' => $order->user_id, 'total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now()]);
        $admin = User::create(['username' => 'booking-sequence-admin', 'email' => 'booking-sequence-admin@example.test', 'role' => 'admin']);
        $kitchen = User::create(['username' => 'booking-sequence-kitchen', 'email' => 'booking-sequence-kitchen@example.test', 'role' => 'kitchen']);
        $booking = BookingTable::create([
            'booking_id' => 'BOOKING-0412261068-B', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => '2026-12-04', 'start_time' => '08:00:00', 'end_time' => '09:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'waiting_approval',
            'preparation_estimated_at' => Carbon::parse('2026-12-04 07:00:00'),
        ]);
        $url = "/api/admin/bookings/{$order->order_id}/workflow";
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'accept'])->assertOk();
        $this->assertSame('scheduled', $booking->fresh()->booking_status);
        $this->assertDatabaseHas('booking_tables', ['booking_id' => $booking->booking_id, 'booking_status' => 'Scheduled']);
        $this->postJson($url, ['action' => 'prep_start'])->assertStatus(422);
        $this->assertNull($order->fresh()->stock_deducted_at);
        $this->assertSame('active', IngredientReservation::where('order_id', $order->order_id)->value('status'));

        Carbon::setTestNow('2026-12-04 07:00:00');
        $this->getJson('/api/admin/kitchen-orders')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/admin/kitchen-orders/dispatch')->assertOk()->assertJsonCount(1, 'order_ids');
        Sanctum::actingAs($kitchen);
        $this->getJson('/api/kitchen/orders')->assertOk()->assertJsonCount(1, 'waiting');
        $this->postJson('/api/kitchen/orders/accept-all')->assertOk()->assertJsonCount(1, 'accepted_order_ids');
        $this->assertNotNull($order->fresh()->stock_deducted_at);
        $this->assertSame('consumed', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'consumption')->count());
        $tableType = TableType::create(['table_type_name' => 'Cooking edit guard', 'capacity' => 4]);
        RestaurantTable::create(['table_number' => 1, 'table_type_id' => $tableType->table_type_id, 'is_active' => true]);
        Sanctum::actingAs($order->user);
        $this->postJson('/api/booking-tables/modify', [
            'order_id' => $order->order_id, 'tables' => [1], 'start_date' => '2026-12-04', 'start_time' => '08:30', 'end_time' => '09:30',
        ])->assertStatus(400);
        $this->postJson('/api/orders/'.$order->order_id.'/refund-request', [
            'request_reason' => 'Plans changed', 'bank_account_number' => '1234567890', 'bank_name' => 'Test Bank', 'account_holder_name' => 'Test Customer',
        ])->assertUnprocessable();

        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'prep_start'])->assertOk();
        $this->assertSame('preparing', $booking->fresh()->booking_status);
        $this->assertDatabaseHas('booking_tables', ['booking_id' => $booking->booking_id, 'booking_status' => 'Preparing']);
        $this->postJson($url, ['action' => 'ready'])->assertStatus(409);
        $item = $order->items()->firstOrFail();
        Sanctum::actingAs($kitchen);
        $this->postJson("/api/kitchen/orders/{$order->order_id}/items/{$item->order_item_id}/prepared")->assertOk();
        $this->postJson("/api/kitchen/orders/{$order->order_id}/complete")->assertOk();
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'ready'])->assertOk();
        $this->assertSame('prepared', $booking->fresh()->booking_status);
        $this->assertDatabaseHas('booking_tables', ['booking_id' => $booking->booking_id, 'booking_status' => 'Prepared']);

        Carbon::setTestNow('2026-12-04 08:00:00');
        Sanctum::actingAs($order->user);
        $this->postJson("/api/booking-tables/{$order->order_id}/presence", ['action' => 'arrived'])->assertOk();
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'guest_arrived'])->assertOk();
        $this->assertSame('dining', $booking->fresh()->booking_status);
        $this->assertDatabaseHas('booking_tables', ['booking_id' => $booking->booking_id, 'booking_status' => 'Dining']);
        Sanctum::actingAs($order->user);
        $this->postJson("/api/booking-tables/{$order->order_id}/presence", ['action' => 'wants_to_leave'])->assertOk();
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'guest_left'])->assertOk();
        $this->assertSame('completed', $booking->fresh()->booking_status);
        $this->assertDatabaseHas('booking_tables', ['booking_id' => $booking->booking_id, 'booking_status' => 'Completed']);
        $this->assertNotNull($booking->fresh()->table_ready_at);
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'consumption')->count());
        Carbon::setTestNow();
    }

    public function test_booking_can_be_modified_after_estimated_prep_time_until_kitchen_actually_starts(): void
    {
        Carbon::setTestNow('2026-12-04 10:45:00');
        [$order] = $this->orderWithReservedIngredient('EDIT-ESTIMATE-1', 'booking_table');
        $type = TableType::create(['table_type_name' => 'Edit booking table', 'capacity' => 5]);
        RestaurantTable::create(['table_number' => 1, 'table_type_id' => $type->table_type_id, 'is_active' => true]);
        $booking = BookingTable::create([
            'booking_id' => 'EDIT-EST-BOOK', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => '2026-12-04', 'start_time' => '11:30:00', 'end_time' => '12:30:00',
            'B_payment_status' => 'paid', 'booking_status' => 'scheduled',
            'preparation_estimated_at' => Carbon::parse('2026-12-04 11:00:00'),
        ]);
        Sanctum::actingAs($order->user);

        $this->postJson('/api/booking-tables/modify', [
            'order_id' => $order->order_id, 'tables' => [1], 'start_date' => '2026-12-04',
            'start_time' => '12:00', 'end_time' => '13:00',
        ])->assertOk();

        $this->assertSame('12:00:00', $booking->fresh()->start_time);
        $this->assertSame('scheduled', $booking->fresh()->booking_status);
        $this->assertNull($booking->fresh()->preparation_started_at);
        Carbon::setTestNow();
    }

    public function test_guest_left_is_internal_until_admin_records_in_person_compensation_without_restoring_consumed_stock(): void
    {
        Carbon::setTestNow('2026-12-04 12:30:00');
        [$order] = $this->orderWithReservedIngredient('BOOK-COMP-1', 'booking_table');
        $booking = BookingTable::create([
            'booking_id' => 'BOOK-COMP-B', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => today()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'preparing', 'guest_arrived_at' => now()->subMinutes(20),
        ]);
        Stock::consumeReservationForOrder($order);
        Sanctum::actingAs($order->user);
        $this->postJson("/api/booking-tables/{$order->order_id}/presence", ['action' => 'wants_to_leave'])->assertOk();
        $this->assertSame('guest_left', $booking->fresh()->booking_status);
        $this->assertDatabaseHas('booking_tables', ['booking_id' => $booking->booking_id, 'booking_status' => 'Guest_left']);

        $admin = User::create(['username' => 'compensation-admin', 'email' => 'compensation-admin@example.test', 'role' => 'admin']);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'guest_late_leave', 'reason' => 'Restaurant paid compensation onsite'])->assertOk();
        $this->assertSame('compensated', $booking->fresh()->booking_status);
        $this->assertDatabaseHas('booking_tables', ['booking_id' => $booking->booking_id, 'booking_status' => 'Compensated']);
        $this->assertSame('consumed', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'consumption')->count());
        $this->assertSame(0, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'release')->count());
        Carbon::setTestNow();
    }

    public function test_delivery_cannot_skip_kitchen_courier_arrival_or_customer_confirmation(): void
    {
        [$order,$delivery,$admin,$kitchen,$courier] = $this->deliveryWorkflowFixture('SEQ');
        Sanctum::actingAs($admin);
        $url = "/api/admin/deliveries/{$delivery->delivery_id}/workflow";
        $this->postJson($url, ['action' => 'accept'])->assertOk();
        foreach (['prep_start', 'ready', 'start_delivery', 'confirm_arrival'] as $action) {
            $this->postJson($url, ['action' => $action])->assertConflict();
        }
        $this->assertNull($order->fresh()->stock_deducted_at);
        $this->startKitchen($order, $admin, $kitchen);
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'prep_start'])->assertOk();
        $this->postJson($url, ['action' => 'ready'])->assertConflict();
        $this->finishKitchen($order, $kitchen);
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'ready'])->assertOk();
        $this->postJson($url, ['action' => 'start_delivery'])->assertConflict();
        $this->claimForCourier($delivery, $admin, $courier);
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'start_delivery'])->assertOk();
        $this->postJson($url, ['action' => 'confirm_arrival'])->assertConflict();
        Sanctum::actingAs($order->user);
        $this->postJson("/api/deliveries/{$delivery->delivery_id}/confirm-received")->assertConflict();
        Sanctum::actingAs($courier);
        $this->postJson("/api/courier/deliveries/{$delivery->delivery_id}/arrived")->assertOk();
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'confirm_arrival'])->assertOk();
        Sanctum::actingAs($order->user);
        $this->postJson("/api/deliveries/{$delivery->delivery_id}/confirm-received")->assertOk();
        $this->assertSame('completed', $delivery->fresh()->delivery_status);
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'consumption')->count());
        $this->assertSame(1, StockDocument::where('order_id', $order->order_id)->count());
    }

    public function test_dispatcher_requires_courier_claim_and_cannot_start_delivery_twice(): void
    {
        [$order,$delivery,$admin,$kitchen,$courier] = $this->deliveryWorkflowFixture('CLAIM');
        $this->prepareDelivery($order, $delivery, $admin, $kitchen);
        Sanctum::actingAs($admin);
        $url = "/api/admin/deliveries/{$delivery->delivery_id}/workflow";
        $this->postJson($url, ['action' => 'start_delivery'])->assertConflict();
        $this->assertNull($delivery->fresh()->courier_user_id);
        $this->claimForCourier($delivery, $admin, $courier);
        Sanctum::actingAs($courier);
        $this->postJson($url, ['action' => 'start_delivery'])->assertForbidden();
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'start_delivery'])->assertOk();
        $started = $delivery->fresh()->delivery_started_at;
        $this->postJson($url, ['action' => 'start_delivery'])->assertConflict();
        $this->assertSame($started->toDateTimeString(), $delivery->fresh()->delivery_started_at->toDateTimeString());
        $this->assertSame(1, DB::table('order_workflow_events')->where('order_id', $order->order_id)->where('action', 'start_delivery')->count());
        $this->assertNull($delivery->fresh()->delivered_at);
    }

    public function test_approval_shortage_keeps_delivery_waiting_without_partial_reservations(): void
    {
        [$order, $delivery, $admin, , , $ingredient] = $this->deliveryWorkflowFixture('APPROVAL-SHORT');
        $order->items()->update(['quantity' => 11]);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'accept'])
            ->assertUnprocessable()->assertJsonValidationErrors('ingredients');
        $this->assertSame('waiting_approval', $delivery->fresh()->delivery_status);
        $this->assertNull($delivery->fresh()->reviewed_at);
        $this->assertFalse(IngredientReservation::where('order_id', $order->order_id)->exists());
        $this->assertSame('1000.000', IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->value('quantity_left'));
    }

    public function test_delivery_accept_keeps_hold_until_kitchen_account_accepts_once(): void
    {
        [$order,$delivery,$admin,$kitchen,$courier,$ingredient] = $this->deliveryWorkflowFixture('HOLD');
        $this->assertFalse(IngredientReservation::where('order_id', $order->order_id)->exists());
        $this->assertSame('1000.000', IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->value('quantity_left'));
        Sanctum::actingAs($admin);
        $url = "/api/admin/deliveries/{$delivery->delivery_id}/workflow";
        $this->postJson($url, ['action' => 'accept'])->assertOk();
        $this->assertSame('active', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->assertSame('1000.000', IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->value('quantity_left'));
        $this->postJson($url, ['action' => 'prep_start'])->assertConflict();
        $this->startKitchen($order, $admin, $kitchen);
        Sanctum::actingAs($kitchen);
        $this->postJson('/api/kitchen/orders/accept-all')->assertOk()->assertJsonCount(0, 'accepted_order_ids');
        Stock::consumeReservationForOrder($order->fresh());
        $this->assertSame('consumed', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->assertSame('900.000', IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->value('quantity_left'));
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'consumption')->count());
    }

    public function test_unscheduled_accepted_delivery_enters_kitchen_queue_and_uses_creation_time_as_sort_fallback(): void
    {
        [$order] = $this->orderWithReservedIngredient('KITCH-NOSCH-01');
        Bill::create([
            'bill_id' => '0712269001', 'order_id' => $order->order_id, 'user_id' => $order->user_id,
            'total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now(),
        ]);
        Delivery::create([
            'delivery_id' => 'KITCH-NOSCH-D-01', 'order_id' => $order->order_id,
            'address' => '1 Test Road', 'D_payment_status' => 'paid', 'delivery_status' => 'scheduled',
            'preferred_delivery_time' => null, 'preparation_estimated_at' => null,
            'ship_at' => null, 'estimated_completion_at' => null,
        ]);
        $admin = User::create(['username' => 'kitchen-unscheduled-admin', 'email' => 'kitchen-unscheduled-admin@example.test', 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/kitchen-orders')->assertOk()
            ->assertJsonPath('data.0.order_id', $order->order_id)
            ->assertJsonPath('data.0.preparation_estimated_at', null);
        $this->postJson('/api/admin/kitchen-orders/dispatch')->assertOk()
            ->assertJsonPath('order_ids.0', $order->order_id);
        $this->assertSame('queued', KitchenOrderRun::whereKey($order->order_id)->value('status'));
        $this->assertNull($order->fresh()->stock_deducted_at);
    }

    private function rejectionCheckoutFixture(string $type = 'delivery'): array
    {
        config(['vnpay.url'=>'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html', 'vnpay.tmn_code'=>'DEMO', 'vnpay.hash_secret'=>'sandbox-test-secret', 'vnpay.return_url'=>'http://localhost:8000/vnpay/return']);
        [$order] = $this->orderWithReservedIngredient('RJ-'.$type, $type);
        Bill::create(['bill_id'=>$type === 'delivery' ? '1312260001' : '1312260002', 'order_id'=>$order->order_id, 'user_id'=>$order->user_id,
            'total_price'=>1000, 'payment_method'=>'vnpay', 'payment_confirmed_at'=>now()]);
        if ($type === 'delivery') {
            $row = Delivery::create(['delivery_id'=>'RJ-DEL', 'order_id'=>$order->order_id, 'address'=>'Test', 'D_payment_status'=>'paid', 'delivery_status'=>'waiting_approval']);
            $endpoint = '/api/admin/deliveries/'.$row->delivery_id.'/workflow';
        } else {
            $row = BookingTable::create(['booking_id'=>'RJ-BOOK', 'order_id'=>$order->order_id, 'table_number'=>1,
                'booking_date'=>today()->addDays(2)->toDateString(), 'start_time'=>'12:00:00', 'end_time'=>'13:00:00', 'B_payment_status'=>'paid', 'booking_status'=>'waiting_approval']);
            $endpoint = '/api/admin/bookings/'.$order->order_id.'/workflow';
        }
        $admin = User::create(['username'=>'reject-admin', 'email'=>'reject-admin@example.test', 'role'=>'admin']);
        Sanctum::actingAs($admin);
        return [$order,$row,$endpoint,$admin];
    }

    private function rejectionCallback(string $url, array $overrides = [], bool $valid = true): string
    {
        parse_str(parse_url($url, PHP_URL_QUERY), $fields);
        unset($fields['vnp_SecureHash']);
        $fields = array_merge($fields, ['vnp_ResponseCode'=>'00','vnp_TransactionStatus'=>'00','vnp_TransactionNo'=>'123456789'], $overrides);
        ksort($fields);
        $query = http_build_query($fields, '', '&', PHP_QUERY_RFC1738);
        return '/vnpay/return?'.$query.'&vnp_SecureHash='.($valid ? hash_hmac('sha512',$query,config('vnpay.hash_secret')) : 'wrong');
    }

    public function test_delivery_rejection_opens_sandbox_and_only_signed_success_finalizes_both_sides(): void
    {
        [$order,$delivery,$endpoint] = $this->rejectionCheckoutFixture();
        $url = $this->postJson($endpoint,['action'=>'reject'])->assertOk()->json('payment_url');
        $this->assertStringStartsWith('https://sandbox.vnpayment.vn/paymentv2/vpcpay.html?', $url);
        $this->assertSame($url,$this->postJson($endpoint,['action'=>'reject'])->assertOk()->json('payment_url'));
        $refund = RefundRequest::where('order_id',$order->order_id)->firstOrFail();
        $this->assertSame('processing',$refund->status);
        $this->assertSame('waiting_approval',$delivery->fresh()->delivery_status);
        $this->assertSame('paid',$delivery->fresh()->D_payment_status);
        $this->assertSame('active',IngredientReservation::where('order_id',$order->order_id)->value('status'));
        $this->postJson($endpoint,['action'=>'accept'])->assertStatus(409);
        $callback = $this->rejectionCallback($url);
        $this->get(str_replace('/vnpay/return?', '/vnpay/ipn?', $callback))->assertOk()->assertJsonPath('RspCode','00');
        $this->assertSame(1, Bill::where('order_id',$order->order_id)->count());
        $this->get($callback)->assertRedirect(app(\App\Services\SandboxRejectionCheckout::class)->resultUrl($refund->getKey()));
        $this->get($callback)->assertRedirect(); // replay does not release/reverse twice
        $this->assertSame('rejected',$delivery->fresh()->delivery_status);
        $this->assertSame('refunded',$delivery->fresh()->D_payment_status);
        $this->assertSame('released',IngredientReservation::where('order_id',$order->order_id)->value('status'));
        $this->assertSame(1,OrderWorkflowEvent::where('order_id',$order->order_id)->where('action','reject')->count());
        $this->getJson('/api/admin/refunds/'.$refund->getKey().'/rejection-result')->assertOk()->assertJsonPath('bill_id','1312260001')->assertJsonPath('username',$order->user->username)->assertJsonPath('status','refunded');
        $this->getJson('/api/admin/deliveries?status=rejected')->assertOk()->assertJsonFragment(['delivery_status'=>'rejected','D_payment_status'=>'refunded']);
        Sanctum::actingAs($order->user);
        $this->getJson('/api/my-bills')->assertOk()->assertJsonFragment(['delivery_status'=>'rejected','D_payment_status'=>'refunded']);
        $this->getJson('/api/refunds')->assertOk()->assertJsonPath('data.data.0.status','refunded');
        $this->postJson('/api/refunds/'.$refund->getKey().'/received')->assertOk()->assertJsonPath('data.status','refund_received');
        $this->getJson('/api/my-bills')->assertOk()->assertJsonFragment(['status'=>'refund_received']);
        Http::assertNothingSent();
    }

    public function test_booking_rejection_cannot_finalize_from_tampered_or_wrong_amount_callback(): void
    {
        [$order,$booking,$endpoint] = $this->rejectionCheckoutFixture('booking_table');
        $url = $this->postJson($endpoint,['action'=>'reject'])->assertOk()->json('payment_url');
        $refund = RefundRequest::where('order_id',$order->order_id)->firstOrFail();
        $this->get($this->rejectionCallback($url, [], false))->assertRedirect();
        $this->get($this->rejectionCallback($url, ['vnp_Amount'=>'999999']))->assertRedirect();
        $this->assertSame('waiting_approval',$booking->fresh()->booking_status);
        $this->assertSame('processing',$refund->fresh()->status);
        Sanctum::actingAs($order->user);
        $this->postJson('/api/refunds/'.$refund->getKey().'/received')->assertStatus(422);
        $this->get($this->rejectionCallback($url))->assertRedirect();
        $this->assertSame('rejected',$booking->fresh()->booking_status);
        $this->assertSame('refunded',$booking->fresh()->B_payment_status);
        $this->getJson('/api/my-bills')->assertOk()->assertJsonFragment(['booking_status'=>'rejected']);
        Http::assertNothingSent();
    }

    public function test_local_customer_cancellation_refund_uses_hosted_vnpay_checkout_and_signed_callback(): void
    {
        config(['app.env'=>'local', 'vnpay.url'=>'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html',
            'vnpay.tmn_code'=>'DEMO', 'vnpay.hash_secret'=>'sandbox-test-secret',
            'vnpay.return_url'=>'http://localhost:8000/vnpay/return']);
        [$order] = $this->orderWithReservedIngredient('CANCEL-SANDBOX-01', 'booking_table');
        Bill::create(['bill_id'=>'1412267001','order_id'=>$order->order_id,'user_id'=>$order->user_id,'total_price'=>1000,
            'payment_method'=>'vnpay','payment_confirmed_at'=>now(),'vnp_txn_ref'=>$order->order_id.'_1234567890',
            'vnp_transaction_no'=>'12345','vnp_paid_at'=>now()]);
        BookingTable::create(['booking_id'=>'CANCEL-SANDBOX-B','order_id'=>$order->order_id,'table_number'=>1,
            'booking_date'=>today()->addDays(2)->toDateString(),'start_time'=>'12:00:00','end_time'=>'13:00:00',
            'B_payment_status'=>'paid','booking_status'=>'scheduled']);
        Sanctum::actingAs($order->user);
        $refund = $this->postJson('/api/orders/'.$order->order_id.'/refund-request', [
            'request_reason'=>'Demo cancellation','bank_account_number'=>'123456789','bank_name'=>'Test Bank',
            'account_holder_name'=>'Test Customer',
        ])->assertOk()->json('data');
        $admin = User::create(['username'=>'cancel-sandbox-admin','email'=>'cancel-sandbox-admin@example.test','role'=>'admin']);
        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/refunds/'.$refund['refund_request_id'].'/approve-cancellation')->assertOk();

        $url = $this->postJson('/api/admin/refunds/'.$refund['refund_request_id'].'/complete')->assertOk()->json('payment_url');
        $this->assertStringStartsWith('https://sandbox.vnpayment.vn/paymentv2/vpcpay.html?', $url);
        $this->assertSame('processing', RefundRequest::findOrFail($refund['refund_request_id'])->status);
        $this->get($this->rejectionCallback($url, [], false))->assertRedirect();
        $this->assertSame('processing', RefundRequest::findOrFail($refund['refund_request_id'])->status);
        $this->get($this->rejectionCallback($url))->assertRedirect();
        $this->assertSame('refunded', RefundRequest::findOrFail($refund['refund_request_id'])->status);
        $this->assertDatabaseHas('booking_tables', ['order_id'=>$order->order_id,'booking_status'=>'cancelled','B_payment_status'=>'refunded']);
        Http::assertNothingSent();
    }

    public function test_cancelled_sandbox_checkout_keeps_order_and_supports_retry_of_old_processing_request(): void
    {
        [$order,$delivery,$endpoint,$admin] = $this->rejectionCheckoutFixture();
        // A processing request left by the previous API flow must also open checkout.
        $refund = RefundRequest::create(['order_id'=>$order->order_id,'user_id'=>$order->user_id,'refund_method'=>'vnpay','status'=>'processing','amount'=>1000,
            'customer_cancelled'=>false,'source_payment_method'=>'vnpay','idempotency_key'=>\App\Services\AdminOrderRejectionService::PREFIX.$order->order_id,'requested_by'=>$admin->getKey(),'requested_at'=>now()]);
        $url = $this->postJson($endpoint,['action'=>'reject'])->assertOk()->json('payment_url');
        $this->get($this->rejectionCallback($url,['vnp_ResponseCode'=>'24','vnp_TransactionStatus'=>'02']))->assertRedirect();
        $this->assertSame('failed',$refund->fresh()->status);
        $this->assertSame('waiting_approval',$delivery->fresh()->delivery_status);
        $this->assertSame('active',IngredientReservation::where('order_id',$order->order_id)->value('status'));
        $newUrl = $this->postJson('/api/admin/refunds/'.$refund->getKey().'/complete')->assertOk()->json('payment_url');
        $this->assertNotSame($url,$newUrl);
        $this->get($this->rejectionCallback($newUrl))->assertRedirect();
        $this->assertSame('refunded',$refund->fresh()->status);
        $this->assertSame(1,RefundRequest::where('order_id',$order->order_id)->count());
        Http::assertNothingSent();
    }

    public function test_automatic_no_show_releases_unconsumed_hold_and_blocks_late_cooking(): void
    {
        Carbon::setTestNow(now()->setTime(8, 0));
        [$order] = $this->orderWithReservedIngredient('FLOW-NOSHOW-READY', 'booking_table');
        $admin = User::create(['username' => 'noshow-ready-admin', 'email' => 'noshow-ready-admin@example.test', 'role' => 'admin']);
        $booking = BookingTable::create([
            'booking_id' => 'FLOW-NOSHOW-READY-B', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:30:00',
            'B_payment_status' => 'paid', 'booking_status' => 'scheduled', 'preparation_estimated_at' => now()->subHours(3),
        ]);
        Sanctum::actingAs($admin);

        Artisan::call('notifications:process-automatic');
        $this->assertSame('released', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'prep_start'])->assertStatus(409);

        $this->assertSame('no_show', $booking->fresh()->booking_status);
        $this->assertDatabaseHas('booking_tables', ['booking_id' => $booking->booking_id, 'booking_status' => 'No_show']);
        $this->assertNull($booking->fresh()->preparation_started_at);
    }

    public function test_automatic_no_show_waits_until_booking_end_without_releasing_hold(): void
    {
        Carbon::setTestNow('2026-12-04 12:30:00');
        [$order] = $this->orderWithReservedIngredient('FLOW-NOSHOW-EARLY', 'booking_table');
        $booking = BookingTable::create([
            'booking_id' => 'FLOW-NOSHOW-EARLY-B', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => '2026-12-04', 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'scheduled', 'preparation_estimated_at' => now()->subHour(),
        ]);
        $admin = User::create(['username' => 'noshow-early-admin', 'email' => 'noshow-early-admin@example.test', 'role' => 'admin']);
        Sanctum::actingAs($admin);
        $url = "/api/admin/bookings/{$order->order_id}/workflow";

        Artisan::call('notifications:process-automatic');

        $this->assertSame('scheduled', $booking->fresh()->booking_status);
        $this->assertNull($booking->fresh()->no_show_at);
        $this->assertSame('active', IngredientReservation::where('order_id', $order->order_id)->value('status'));
    }

    public function test_no_show_after_prep_start_records_no_show_without_claiming_guest_left_or_releasing_consumption(): void
    {
        [$order] = $this->orderWithReservedIngredient('FLOW-NOSHOW-1', 'booking_table');
        Stock::consumeReservationForOrder($order);
        $admin = User::create(['username' => 'noshow-admin', 'email' => 'noshow-admin@example.test', 'role' => 'admin']);
        $booking = BookingTable::create([
            'booking_id' => 'FLOW-BOOKING-1', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:30:00',
            'B_payment_status' => 'paid', 'booking_status' => 'preparing', 'preparation_started_at' => now()->subMinutes(5),
        ]);
        Sanctum::actingAs($admin);

        Artisan::call('notifications:process-automatic');

        $booking->refresh();
        $this->assertSame('no_show', $booking->booking_status);
        $this->assertNotNull($booking->no_show_at);
        $this->assertNull($booking->guest_left_at);
        $this->assertSame('consumed', IngredientReservation::where('order_id', $order->order_id)->value('status'));
    }

    public function test_courier_claim_arrival_and_customer_receipt_are_owned_and_audited(): void
    {
        [$order,$delivery,$admin,$kitchen,$courier] = $this->deliveryWorkflowFixture('AUDIT');
        $this->prepareDelivery($order, $delivery, $admin, $kitchen);
        $this->claimForCourier($delivery, $admin, $courier);
        $other = User::factory()->create(['role' => 'staff']);
        UserOrderTaskPermission::create(['user_id' => $other->user_id, 'permissions' => ['courier']]);
        Sanctum::actingAs($other);
        $this->postJson("/api/courier/deliveries/{$delivery->delivery_id}/claim")->assertConflict();
        $this->postJson("/api/courier/deliveries/{$delivery->delivery_id}/arrived")->assertForbidden();
        Sanctum::actingAs($admin);
        $url = "/api/admin/deliveries/{$delivery->delivery_id}/workflow";
        $this->postJson($url, ['action' => 'start_delivery'])->assertOk();
        Sanctum::actingAs($courier);
        $this->postJson("/api/courier/deliveries/{$delivery->delivery_id}/arrived")->assertOk();
        $this->postJson("/api/courier/deliveries/{$delivery->delivery_id}/arrived")->assertOk();
        $this->assertDatabaseHas('order_workflow_events', ['order_id' => $order->order_id, 'action' => 'courier_claimed', 'actor_id' => $courier->user_id]);
        $this->assertSame(1, DB::table('order_workflow_events')->where('order_id', $order->order_id)->where('action', 'courier_arrived')->count());
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'confirm_arrival'])->assertOk();
        $this->postJson("/api/deliveries/{$delivery->delivery_id}/confirm-received")->assertForbidden();
        Sanctum::actingAs($order->user);
        $this->postJson("/api/deliveries/{$delivery->delivery_id}/confirm-received")->assertOk();
        $this->assertDatabaseHas('order_workflow_events', ['order_id' => $order->order_id, 'action' => 'customer_confirmed_received', 'actor_id' => $order->user_id]);
    }

    public function test_removed_receipt_code_actions_cannot_complete_delivery(): void
    {
        [$order,$delivery,$admin] = $this->deliveryWorkflowFixture('NOOTP');
        $delivery->update(['delivery_status' => 'shipping', 'delivery_started_at' => now()]);
        Sanctum::actingAs($admin);
        foreach (['request_receipt_code', 'verify_receipt_code', 'delivered'] as $action) {
            $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => $action, 'receipt_code' => '123456'])->assertUnprocessable();
        }
        $this->assertSame('shipping', $delivery->fresh()->delivery_status);
        $this->assertNull($delivery->fresh()->delivered_at);
        $this->assertDatabaseMissing('user_notifications', ['type' => 'delivery_receipt_otp']);
    }

    public function test_customer_confirmation_needs_no_otp_email_and_records_once(): void
    {
        [$order,$delivery] = $this->deliveryWorkflowFixture('RECEIPT');
        $delivery->update(['delivery_status' => 'awaiting_customer', 'delivery_started_at' => now(), 'courier_arrived_at' => now()]);
        Sanctum::actingAs($order->user);
        $this->postJson("/api/deliveries/{$delivery->delivery_id}/confirm-received")->assertOk();
        $time = $delivery->fresh()->delivered_at;
        $this->postJson("/api/deliveries/{$delivery->delivery_id}/confirm-received")->assertConflict();
        $this->assertSame($time->toDateTimeString(), $delivery->fresh()->delivered_at->toDateTimeString());
        $this->assertSame(1, DB::table('order_workflow_events')->where('order_id', $order->order_id)->where('action', 'customer_confirmed_received')->count());
        Mail::assertNothingSent();
    }

    public function test_elapsed_eta_never_replaces_explicit_customer_receipt(): void
    {
        [$order,$delivery] = $this->deliveryWorkflowFixture('LATE');
        $delivery->update(['delivery_status' => 'shipping', 'delivery_started_at' => now()->subHours(2), 'estimated_completion_at' => now()->subHour()]);
        Delivery::autoCompleteExpired();
        Artisan::call('notifications:process-automatic');
        Sanctum::actingAs($order->user);
        $this->postJson("/api/deliveries/{$delivery->delivery_id}/confirm-received")->assertConflict();
        $this->assertSame('shipping', $delivery->fresh()->delivery_status);
        $this->assertNull($delivery->fresh()->delivered_at);
    }

    public function test_removed_failure_action_cannot_refund_or_restore_cooked_stock(): void
    {
        [$order,$delivery,$admin,$kitchen] = $this->deliveryWorkflowFixture('NOFAIL');
        $this->prepareDelivery($order, $delivery, $admin, $kitchen);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'failed', 'reason' => 'Customer unavailable'])->assertUnprocessable();
        $this->assertSame('prepared', $delivery->fresh()->delivery_status);
        $this->assertSame('paid', $delivery->fresh()->D_payment_status);
        $this->assertDatabaseMissing('refund_requests', ['order_id' => $order->order_id]);
        $this->assertSame('consumed', IngredientReservation::where('order_id', $order->order_id)->value('status'));
    }

    public function test_unsupported_dispatch_reschedule_does_not_overwrite_actual_times(): void
    {
        [$order,$delivery,$admin] = $this->deliveryWorkflowFixture('NOSCHED');
        $actual = now()->subMinutes(20);
        $eta = now()->addHour();
        $delivery->update(['delivery_status' => 'preparing', 'preparation_started_at' => $actual, 'estimated_completion_at' => $eta]);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'reschedule', 'estimated_completion_at' => now()->addHours(2)->toDateTimeString(), 'reason' => 'Delay'])->assertUnprocessable();
        $this->assertSame($actual->toDateTimeString(), $delivery->fresh()->preparation_started_at->toDateTimeString());
        $this->assertSame($eta->toDateTimeString(), $delivery->fresh()->estimated_completion_at->toDateTimeString());
    }

    public function test_dispatch_start_records_actual_time_without_overwriting_existing_estimates(): void
    {
        [$order,$delivery,$admin,$kitchen,$courier] = $this->deliveryWorkflowFixture('ETA');
        $this->prepareDelivery($order, $delivery, $admin, $kitchen);
        $this->claimForCourier($delivery, $admin, $courier);
        $before = $delivery->fresh();
        $eta = $before->estimated_completion_at;
        $prep = $before->preparation_started_at;
        $ready = $before->ready_at;
        Carbon::setTestNow(now()->addMinutes(15));
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'start_delivery'])->assertOk();
        $fresh = $delivery->fresh();
        $this->assertSame(now()->toDateTimeString(), $fresh->delivery_started_at->toDateTimeString());
        $this->assertSame($eta->toDateTimeString(), $fresh->estimated_completion_at->toDateTimeString());
        $this->assertSame($prep->toDateTimeString(), $fresh->preparation_started_at->toDateTimeString());
        $this->assertSame($ready->toDateTimeString(), $fresh->ready_at->toDateTimeString());
        $this->assertDatabaseHas('order_workflow_events', ['order_id' => $order->order_id, 'action' => 'start_delivery', 'from_state' => 'prepared', 'to_state' => 'shipping']);
    }

    public function test_dispatch_cancel_records_vnpay_refund_once(): void
    {
        $admin = User::create(['username' => 'dispatch-cancel-admin', 'email' => 'dispatch-cancel-admin@example.test', 'role' => 'admin']);
        $customer = User::create(['username' => 'dispatch-cancel-vnp', 'email' => 'dispatch-cancel-vnp@example.test']);
        $order = Order::create(['order_id' => 'DCP-VNP', 'user_id' => $customer->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $delivery = Delivery::create(['delivery_id' => 'DC-VNP', 'order_id' => $order->order_id, 'address' => 'Cancel Road', 'D_payment_status' => 'paid', 'delivery_status' => 'scheduled']);
        Bill::create(['bill_id' => 'BC-VNP', 'order_id' => $order->order_id, 'user_id' => $customer->user_id, 'total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now()]);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'cancel', 'reason' => 'Restaurant cannot fulfill this order'])->assertOk();
        $this->assertDatabaseHas('refund_requests', ['order_id' => $order->order_id, 'refund_method' => 'vnpay', 'status' => 'pending']);
        $this->assertSame('refund_pending', $delivery->fresh()->D_payment_status);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'cancel', 'reason' => 'Duplicate cancellation'])->assertStatus(409);
        $this->assertSame(1, RefundRequest::where('order_id', $order->order_id)->count());
    }

    public function test_dispatch_cancel_is_rejected_after_kitchen_consumes_inventory(): void
    {
        [$order,$delivery,$admin,$kitchen] = $this->deliveryWorkflowFixture('NOCANCEL');
        $this->prepareDelivery($order, $delivery, $admin, $kitchen);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'cancel', 'reason' => 'After cooking'])->assertConflict();
        $this->assertSame('prepared', $delivery->fresh()->delivery_status);
        $this->assertSame('paid', $delivery->fresh()->D_payment_status);
        $this->assertDatabaseMissing('refund_requests', ['order_id' => $order->order_id]);
        $this->assertSame('consumed', IngredientReservation::where('order_id', $order->order_id)->value('status'));
    }

    public function test_removed_resume_action_cannot_restart_old_delivery(): void
    {
        [$order,$delivery,$admin] = $this->deliveryWorkflowFixture('NORESUME');
        $delivery->update(['delivery_status' => 'shipping', 'delivery_started_at' => now()->subDay()]);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'resume_delivery', 'reason' => 'Try again'])->assertUnprocessable();
        $this->assertSame('shipping', $delivery->fresh()->delivery_status);
        $this->assertNull($delivery->fresh()->delivered_at);
    }

    public function test_removed_no_show_handling_cannot_deduct_stock_after_automatic_release(): void
    {
        Carbon::setTestNow(now()->setTime(8, 0));
        [$order, $ingredient] = $this->orderWithReservedIngredient('NOSHOW-HANDLING-1', 'booking_table');
        $admin = User::create(['username' => 'noshow-handling-admin', 'email' => 'noshow-handling-admin@example.test', 'role' => 'admin']);
        $booking = BookingTable::create([
            'booking_id' => 'NOSHOW-HANDLING-B1', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'scheduled', 'preparation_estimated_at' => now()->subHour(),
        ]);
        Sanctum::actingAs($admin);

        $url = "/api/admin/bookings/{$order->order_id}/workflow";
        Artisan::call('notifications:process-automatic');
        $this->postJson($url, ['action' => 'no_show_food_handling', 'handling' => 'waste', 'reason' => 'Discarded by kitchen'])->assertUnprocessable();
        $this->postJson($url, ['action' => 'prep_start'])->assertStatus(409);
        $this->postJson($url, ['action' => 'ready'])->assertStatus(409);

        $this->assertSame('no_show', $booking->fresh()->booking_status);
        $this->assertSame('released', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->assertSame('1000.000', IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->value('quantity_left'));
    }

    public function test_removed_failure_resolution_does_not_create_refund(): void
    {
        [$order,$delivery,$admin] = $this->deliveryWorkflowFixture('NORESOLVE');
        $delivery->update(['delivery_status' => 'shipping', 'shipping_fee' => 15000]);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'resolve_failure', 'resolution_reason' => 'Cannot deliver'])->assertUnprocessable();
        $this->assertSame('paid', $delivery->fresh()->D_payment_status);
        $this->assertDatabaseMissing('refund_requests', ['order_id' => $order->order_id]);
        $this->assertSame(15000, $delivery->fresh()->shipping_fee);
    }

    public function test_preordered_booking_ready_time_is_separate_and_cannot_be_overwritten(): void
    {
        Carbon::setTestNow(now()->setTime(8, 0));
        [$order] = $this->orderWithReservedIngredient('BOOKING-READY-1', 'booking_table');
        $admin = User::create(['username' => 'booking-ready-admin', 'email' => 'booking-ready-admin@example.test', 'role' => 'admin']);
        $booking = BookingTable::create([
            'booking_id' => 'BOOKING-READY-ROW', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => today()->toDateString(),
            'start_time' => now()->addHours(2)->format('H:i:s'), 'end_time' => now()->addHours(3)->format('H:i:s'),
            'B_payment_status' => 'paid', 'booking_status' => 'scheduled', 'prep_confirmed_at' => now()->subMinutes(30),
            'preparation_estimated_at' => now()->subMinute(),
        ]);
        Sanctum::actingAs($admin);

        $kitchen = User::factory()->create(['role' => 'kitchen']);
        $this->startKitchen($order, $admin, $kitchen);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'prep_start'])->assertOk();
        $this->assertSame('consumed', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->finishKitchen($order, $kitchen);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'ready'])->assertOk();
        $readyAt = $booking->fresh()->ready_at;
        $this->assertNotNull($readyAt);
        $this->assertNotNull($booking->fresh()->preparation_estimated_at);
        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'ready'])->assertStatus(409);
        $this->assertSame($readyAt->toDateTimeString(), $booking->fresh()->ready_at->toDateTimeString());
        $this->assertSame('prepared', $booking->fresh()->booking_status);
    }

    public function test_booking_transfer_keeps_source_order_and_creates_delivery_without_an_additional_payment(): void
    {
        [$order] = $this->orderWithReservedIngredient('BOOKING-TRANSFER-1', 'booking_table');
        Stock::consumeReservationForOrder($order);
        $customer = $order->user;
        $admin = User::create(['username' => 'transfer-admin', 'email' => 'transfer-admin@example.test', 'role' => 'admin']);
        Bill::create(['bill_id' => 'TRANSFER-BILL-1', 'order_id' => $order->order_id, 'user_id' => $customer->user_id, 'total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now()]);
        $booking = BookingTable::create([
            'booking_id' => 'TRANSFER-BOOKING-1', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => today()->toDateString(),
            'start_time' => now()->addHour()->format('H:i:s'), 'end_time' => now()->addHours(2)->format('H:i:s'),
            'B_payment_status' => 'paid', 'booking_status' => 'preparing', 'ready_at' => now(),
            'preparation_started_at' => now()->subMinutes(20),
        ]);
        $distance = \Mockery::mock(DeliveryDistanceService::class);
        $distance->shouldReceive('calculateForAddress')->once()->with('New delivery address')->andReturn([
            'lat' => 10.1, 'lng' => 106.1, 'distance_km' => 2.5, 'duration_minutes' => 12, 'shipping_fee' => 0,
        ]);
        $this->app->instance(DeliveryDistanceService::class, $distance);
        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/booking-delivery-transfers', [
            'order_id' => $order->order_id, 'address' => 'New delivery address', 'reason' => 'Guest needs delivery instead',
        ])->assertOk();
        $transferId = $response->json('data.transfer_id');
        $this->assertSame('awaiting_dispatch', $response->json('data.status'));
        $this->assertSame('preparing', $response->json('data.previous_booking_status'));

        Sanctum::actingAs($admin);
        $this->postJson("/api/booking-delivery-transfers/{$transferId}/review", ['action' => 'accept'])->assertOk();

        $this->assertSame('booking_table', $order->fresh()->order_type);
        $this->assertSame('converted_to_delivery', $booking->fresh()->booking_status);
        $this->assertDatabaseHas('deliveries', ['order_id' => $order->order_id, 'D_payment_status' => 'paid', 'delivery_status' => 'prepared', 'shipping_fee' => 0]);
        $this->assertSame('accepted', BookingDeliveryTransfer::whereKey($transferId)->value('status'));
        $this->assertSame(2, (int) $customer->fresh()->cancel_attempts_left);
        $this->postJson("/api/booking-delivery-transfers/{$transferId}/review", ['action' => 'accept'])->assertOk();
        $this->assertSame(2, (int) $customer->fresh()->cancel_attempts_left);
        $this->assertSame('consumed', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->assertDatabaseHas('order_workflow_events', ['order_id' => $order->order_id, 'action' => 'transfer_accepted', 'target_type' => 'booking_transfer']);
    }

    public function test_booking_transfer_preserves_original_booking_and_separate_delivery_estimates(): void
    {
        [$order] = $this->orderWithReservedIngredient('BTR-UNREADY', 'booking_table');
        $customer = $order->user;
        $admin = User::create(['username' => 'early-transfer-admin', 'email' => 'early-transfer-admin@example.test', 'role' => 'admin']);
        $prepAt = now()->addMinutes(5);
        Bill::create([
            'bill_id' => 'BTR-BILL', 'order_id' => $order->order_id,
            'user_id' => $customer->user_id, 'total_price' => 1000, 'payment_method' => 'vnpay',
            'payment_confirmed_at' => now(),
        ]);
        $booking = BookingTable::create([
            'booking_id' => 'BTR-BOOK', 'order_id' => $order->order_id,
            'table_number' => 3, 'booking_date' => today()->toDateString(),
            'start_time' => now()->addHour()->format('H:i:s'), 'end_time' => now()->addHours(2)->format('H:i:s'),
            'B_payment_status' => 'paid', 'booking_status' => 'scheduled',
            'preparation_estimated_at' => $prepAt,
        ]);
        $distance = \Mockery::mock(DeliveryDistanceService::class);
        $distance->shouldReceive('calculateForAddress')->once()->with('New early-transfer address')->andReturn([
            'lat' => 10.2, 'lng' => 106.2, 'distance_km' => 2.0, 'duration_minutes' => 15, 'shipping_fee' => 0,
        ]);
        $this->app->instance(DeliveryDistanceService::class, $distance);
        Sanctum::actingAs($customer);

        $request = $this->postJson('/api/booking-delivery-transfers', [
            'order_id' => $order->order_id, 'address' => 'New early-transfer address', 'reason' => 'Guest changed plans',
        ])->assertOk();
        $transferId = $request->json('data.transfer_id');
        $this->assertSame('awaiting_dispatch', $request->json('data.status'));
        $this->assertSame('scheduled', $request->json('data.previous_booking_status'));

        Sanctum::actingAs($admin);
        $accepted = $this->postJson("/api/booking-delivery-transfers/{$transferId}/review", ['action' => 'accept'])->assertOk();
        $deliveryId = $accepted->json('delivery_id');
        $delivery = Delivery::findOrFail($deliveryId);
        $this->assertSame('scheduled', $delivery->delivery_status);
        $this->assertNull($delivery->preparation_started_at);
        $this->assertNull($delivery->ready_at);
        $this->assertNull($delivery->delivery_started_at);
        $this->assertTrue($delivery->estimated_completion_at->gt($delivery->ship_at));
        $this->assertSame('booking_table', $order->fresh()->order_type);
        $this->assertSame('converted_to_delivery', $booking->fresh()->booking_status);
    }

    public function test_preparing_booking_can_transfer_without_an_additional_payment(): void
    {
        [$order] = $this->orderWithReservedIngredient('BOOKING-TRANSFER-2', 'booking_table');
        $customer = $order->user;
        $customer->forceFill(['cancel_attempts_left' => 1, 'attempts_week_start' => now()->startOfWeek(Carbon::MONDAY)->toDateString()])->save();
        $admin = User::create(['username' => 'transfer-fee-admin', 'email' => 'transfer-fee-admin@example.test', 'role' => 'admin']);
        BookingTable::create([
            'booking_id' => 'TRANSFER-BOOKING-2', 'order_id' => $order->order_id,
            'table_number' => 2, 'booking_date' => today()->toDateString(),
            'start_time' => now()->addHour()->format('H:i:s'), 'end_time' => now()->addHours(2)->format('H:i:s'),
            'B_payment_status' => 'paid', 'booking_status' => 'preparing', 'ready_at' => now(),
            'preparation_started_at' => now()->subMinutes(20),
        ]);
        $distance = \Mockery::mock(DeliveryDistanceService::class);
        $distance->shouldReceive('calculateForAddress')->once()->andReturn([
            'lat' => 10.1, 'lng' => 106.1, 'distance_km' => 3.5, 'duration_minutes' => 15, 'shipping_fee' => 2500,
        ]);
        $this->app->instance(DeliveryDistanceService::class, $distance);
        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/booking-delivery-transfers', [
            'order_id' => $order->order_id, 'address' => 'Current delivery address', 'reason' => 'Guest requested delivery during preparation',
        ])->assertOk();
        $transferId = $response->json('data.transfer_id');
        $this->assertSame('awaiting_dispatch', $response->json('data.status'));
        $this->assertSame(0, $customer->fresh()->availableCancelAttempts());
        Sanctum::actingAs($admin);
        $this->postJson("/api/booking-delivery-transfers/{$transferId}/review", ['action' => 'accept'])->assertOk();
        $this->assertSame('accepted', BookingDeliveryTransfer::whereKey($transferId)->value('status'));
        $this->assertDatabaseHas('deliveries', ['order_id' => $order->order_id, 'delivery_status' => 'prepared', 'shipping_fee' => 0]);
        $this->assertSame('converted_to_delivery', BookingTable::where('order_id', $order->order_id)->value('booking_status'));
        $this->assertSame(1, (int) $customer->fresh()->cancel_attempts_left);
        $this->assertSame(0, $customer->fresh()->availableCancelAttempts());
    }

    public function test_booking_transfer_is_rejected_after_admin_confirms_guest_arrival(): void
    {
        [$order] = $this->orderWithReservedIngredient('BTR-ARRIVED', 'booking_table');
        Bill::create([
            'bill_id' => 'BTR-ARRIVED-BILL', 'order_id' => $order->order_id,
            'user_id' => $order->user_id, 'total_price' => 1000, 'payment_method' => 'vnpay',
            'payment_confirmed_at' => now(),
        ]);
        $booking = BookingTable::create([
            'booking_id' => 'BTR-ARRIVED-ROW', 'order_id' => $order->order_id,
            'table_number' => 5, 'booking_date' => today()->toDateString(),
            'start_time' => now()->addHour()->format('H:i:s'), 'end_time' => now()->addHours(2)->format('H:i:s'),
            'B_payment_status' => 'paid', 'booking_status' => 'diner_arrived',
            'customer_arrival_reported_at' => now()->subMinutes(5), 'guest_arrived_at' => now(),
        ]);
        $distance = \Mockery::mock(DeliveryDistanceService::class);
        $distance->shouldNotReceive('calculateForAddress');
        $this->app->instance(DeliveryDistanceService::class, $distance);
        Sanctum::actingAs($order->user);

        $this->postJson('/api/booking-delivery-transfers', [
            'order_id' => $order->order_id, 'address' => 'Current delivery address', 'reason' => 'Guest changed plans',
        ])->assertStatus(422);

        $this->assertSame('diner_arrived', $booking->fresh()->booking_status);
        $this->assertDatabaseMissing('booking_delivery_transfers', ['order_id' => $order->order_id]);
    }

    public function test_weekly_attempts_roll_over_on_monday_in_application_timezone(): void
    {
        $user = User::create([
            'username' => 'weekly-timezone-user', 'email' => 'weekly-timezone-user@example.test',
        ]);
        $user->forceFill(['cancel_attempts_left' => 0, 'modify_attempts_left' => 1, 'attempts_week_start' => '2026-11-23'])->save();
        Carbon::setTestNow(Carbon::parse('2026-11-30 00:05:00', config('app.timezone')));

        $user->refreshWeeklyAttempts();

        $this->assertSame('2026-11-30', $user->fresh()->attempts_week_start->toDateString());
        $this->assertSame(2, (int) $user->fresh()->cancel_attempts_left);
        $this->assertSame(2, (int) $user->fresh()->modify_attempts_left);
        Carbon::setTestNow();
    }

    public function test_vnpay_booking_cancellation_waits_for_admin_approval_then_enters_refund_queue(): void
    {
        $customer = User::create(['username' => 'cancel-booking-customer', 'email' => 'cancel-booking-customer@example.test', 'cancel_attempts_left' => 2]);
        $order = Order::create(['order_id' => 'CANCEL-BOOKING-VNP', 'user_id' => $customer->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 1000]);
        Bill::create(['bill_id' => 'CANCEL-BOOKING-BILL', 'order_id' => $order->order_id, 'user_id' => $customer->user_id, 'total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now(), 'vnp_txn_ref' => $order->order_id . '_1234567890', 'vnp_transaction_no' => '12345', 'vnp_paid_at' => now()->subMinutes(5)]);
        BookingTable::create([
            'booking_id' => 'CANCEL-BOOKING-ROW', 'order_id' => $order->order_id, 'table_number' => 1,
            'booking_date' => today()->toDateString(), 'start_time' => now()->addHour()->format('H:i:s'), 'end_time' => now()->addHours(2)->format('H:i:s'),
            'B_payment_status' => 'paid', 'booking_status' => 'scheduled', 'preparation_estimated_at' => now()->subMinute(),
        ]);
        Sanctum::actingAs($customer);

        $cancelPayload = ['request_reason' => 'Unable to attend', 'bank_account_number' => '1234567890', 'bank_name' => 'Test Bank', 'account_holder_name' => 'Test Customer'];
        $refundResponse = $this->postJson('/api/orders/'.$order->order_id.'/refund-request', $cancelPayload)->assertOk()->assertJsonPath('data.status', 'cancellation_pending');
        $refundId = $refundResponse->json('data.refund_request_id');
        $this->assertDatabaseHas('booking_tables', ['order_id' => $order->order_id, 'booking_status' => 'cancellation_pending', 'B_payment_status' => 'paid']);
        $this->assertDatabaseHas('refund_requests', ['order_id' => $order->order_id, 'status' => 'cancellation_pending', 'customer_cancelled' => true]);
        $admin = User::create(['username' => 'cancel-booking-admin', 'email' => 'cancel-booking-admin@example.test', 'role' => 'admin']);
        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/refunds/'.$refundId.'/approve-cancellation')->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertDatabaseHas('booking_tables', ['order_id' => $order->order_id, 'booking_status' => 'cancelled', 'B_payment_status' => 'refund_pending']);
        Sanctum::actingAs($customer);
        $this->assertSame(2, (int) $customer->fresh()->cancel_attempts_left);
        $this->assertSame(1, $customer->fresh()->availableCancelAttempts());
        $this->postJson('/api/orders/'.$order->order_id.'/refund-request', $cancelPayload + ['request_reason' => 'Duplicate'])->assertOk();
        $this->assertSame(1, RefundRequest::where('order_id', $order->order_id)->count());
        $this->assertSame(2, (int) $customer->fresh()->cancel_attempts_left);
        $this->assertSame(1, $customer->fresh()->availableCancelAttempts());

        $secret = 'booking-cancel-refund-secret';
        $payload = $this->signedRefundResponse($order->order_id, $order->order_id . '_1234567890', $secret);
        Http::fake(['https://vnpay.test/*' => Http::response($payload, 200)]);
        config(['vnpay.tmn_code' => 'TESTCODE', 'vnpay.hash_secret' => $secret,
            'vnpay.api_url' => 'https://vnpay.test/merchant/refund', 'vnpay.api_ip' => '192.0.2.20']);
        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/refunds/'.$refundId.'/complete')->assertOk()
            ->assertJsonPath('data.status', 'refunded');
        $this->assertDatabaseHas('booking_tables', ['order_id' => $order->order_id, 'booking_status' => 'cancelled', 'B_payment_status' => 'refunded']);
        Sanctum::actingAs($customer);
        $this->postJson('/api/refunds/'.$refundId.'/received')->assertOk()
            ->assertJsonPath('data.status', 'refund_received');
        $this->assertSame(1, (int) $customer->fresh()->cancel_attempts_left);
        Http::assertSentCount(1);
    }

    public function test_kitchen_completion_requires_every_portion_and_rejects_extra_prepared_events(): void
    {
        [$order, $delivery, $admin, $kitchen, , $ingredient] = $this->deliveryWorkflowFixture('PORTION-GUARD');
        $item = $order->items->first();
        $item->update(['quantity' => 2]);
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'accept'])->assertOk();
        $this->startKitchen($order, $admin, $kitchen);
        $stockAfterStart = IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->value('quantity_left');
        $documentsAfterStart = StockDocument::count();
        $this->assertSame('800.000', $stockAfterStart);
        $completeUrl = "/api/kitchen/orders/{$order->order_id}/complete";
        $portionUrl = "/api/kitchen/orders/{$order->order_id}/items/{$item->order_item_id}/prepared";

        $this->postJson($completeUrl)->assertConflict();
        $this->postJson($portionUrl)->assertOk()->assertJsonPath('prepared_quantity', 1)
            ->assertJsonPath('order_ready_to_complete', false);
        $this->postJson($completeUrl)->assertConflict();
        $this->assertSame('cooking', KitchenOrderRun::findOrFail($order->order_id)->status);
        $this->assertNull(KitchenOrderRun::findOrFail($order->order_id)->completed_at);

        $this->postJson($portionUrl)->assertOk()->assertJsonPath('prepared_quantity', 2)
            ->assertJsonPath('order_ready_to_complete', true);
        $this->postJson($portionUrl)->assertConflict();
        $this->postJson($completeUrl)->assertOk();
        $completedAt = KitchenOrderRun::findOrFail($order->order_id)->completed_at->toIso8601String();
        $this->postJson($completeUrl)->assertConflict();
        $this->assertSame($completedAt, KitchenOrderRun::findOrFail($order->order_id)->completed_at->toIso8601String());
        $this->assertSame(2, (int) $item->fresh()->prepared_quantity);
        $this->assertSame(2, DB::table('order_workflow_events')->where('order_id', $order->order_id)->where('action', 'kitchen_item_prepared')->count());
        $this->assertSame(1, DB::table('order_workflow_events')->where('order_id', $order->order_id)->where('action', 'kitchen_order_completed')->count());
        $this->assertSame($stockAfterStart, IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->value('quantity_left'));
        $this->assertSame($documentsAfterStart, StockDocument::count());
    }

    public function test_courier_stays_busy_until_customer_receipt_then_can_claim_next_published_order(): void
    {
        [$firstOrder, $firstDelivery, $admin, $kitchen, $courier] = $this->deliveryWorkflowFixture('BUSY-FIRST');
        [$secondOrder, $secondDelivery] = $this->deliveryWorkflowFixture('BUSY-SECOND');
        $this->prepareDelivery($firstOrder, $firstDelivery, $admin, $kitchen);
        $this->prepareDelivery($secondOrder, $secondDelivery, $admin, $kitchen);
        $this->claimForCourier($firstDelivery, $admin, $courier);
        $claimNext = "/api/courier/deliveries/{$secondDelivery->delivery_id}/claim";

        $this->postJson($claimNext)->assertConflict();
        $this->getJson('/api/courier/deliveries')->assertOk()->assertJsonCount(0, 'queue')
            ->assertJsonPath('active.delivery_id', $firstDelivery->delivery_id);
        $this->assertNull($secondDelivery->fresh()->courier_user_id);

        Sanctum::actingAs($admin);
        $workflow = "/api/admin/deliveries/{$firstDelivery->delivery_id}/workflow";
        $this->postJson($workflow, ['action' => 'start_delivery'])->assertOk();
        Sanctum::actingAs($courier);
        $this->postJson("/api/courier/deliveries/{$firstDelivery->delivery_id}/arrived")->assertOk();
        Sanctum::actingAs($admin);
        $this->postJson($workflow, ['action' => 'confirm_arrival'])->assertOk();
        Sanctum::actingAs($courier);
        $this->postJson($claimNext)->assertConflict();
        $this->assertSame('awaiting_customer', $firstDelivery->fresh()->delivery_status);

        Sanctum::actingAs($firstOrder->user);
        $this->postJson("/api/deliveries/{$firstDelivery->delivery_id}/confirm-received")->assertOk();
        Sanctum::actingAs($courier);
        $this->getJson('/api/courier/deliveries')->assertOk()->assertJsonPath('active', null)
            ->assertJsonFragment(['delivery_id' => $secondDelivery->delivery_id]);
        $this->postJson($claimNext)->assertOk();
        $this->assertSame($courier->user_id, $secondDelivery->fresh()->courier_user_id);
        $this->assertSame('prepared', $secondDelivery->fresh()->delivery_status);
        $this->assertSame(1, DB::table('order_workflow_events')->where('order_id', $secondOrder->order_id)->where('action', 'courier_claimed')->count());
    }

    public function test_delivery_cancellation_requires_all_refund_fields_in_the_selected_language(): void
    {
        [$order,$delivery] = $this->deliveryWorkflowFixture('CANCEL-FORM');
        Sanctum::actingAs($order->user);
        $url = '/api/orders/'.$order->order_id.'/refund-request';
        $this->postJson($url,['request_reason'=>'Please cancel'],['Accept-Language'=>'vi'])->assertUnprocessable()
            ->assertJsonPath('message','Vui lòng nhập số tài khoản nhận hoàn.')
            ->assertJsonValidationErrors(['bank_account_number','bank_name','account_holder_name']);
        $this->postJson($url,['request_reason'=>'Please cancel'],['Accept-Language'=>'en'])->assertUnprocessable()
            ->assertJsonPath('message','Please enter the refund bank account number.');
        $this->assertSame('waiting_approval',$delivery->fresh()->delivery_status);
        $this->assertSame(0,RefundRequest::where('order_id',$order->order_id)->count());
        $this->postJson($url,['request_reason'=>'Please cancel','bank_account_number'=>'123456789','bank_name'=>'Test bank','account_holder_name'=>'TEST CUSTOMER'],['Accept-Language'=>'vi'])
            ->assertOk()->assertJsonPath('data.status','cancellation_pending');
        $this->assertDatabaseHas('refund_requests',['order_id'=>$order->order_id,'bank_account_number'=>'123456789','bank_name'=>'Test bank','account_holder_name'=>'TEST CUSTOMER']);
    }

    public function test_new_dish_paid_delivery_blocks_deletion_through_workflow_then_allows_after_completion(): void
    {
        [$order,$ingredient] = $this->orderWithReservedIngredient('SOFT-DELETE-FLOW',reserve:false);
        $dish = $order->items->first()->dish;
        \App\Models\DishRecipeVersion::create(['dish_id'=>$dish->dish_id,'version'=>1,'status'=>'published','snapshot'=>['ingredients'=>[['ingredient_id'=>$ingredient->ingredient_id,'role'=>'required_fixed','quantities'=>['unit'=>'g','standard'=>100]]]]]);
        $delivery = Delivery::create(['delivery_id'=>'0412262999','order_id'=>$order->order_id,'address'=>'Test Road','D_payment_status'=>'unpaid','delivery_status'=>'waiting_payment','estimated_duration_minutes'=>20]);
        $admin = User::factory()->create(['role'=>'admin']);
        $kitchen = User::factory()->create(['role'=>'kitchen']);
        $courier = User::factory()->create(['role'=>'staff']);
        UserOrderTaskPermission::create(['user_id'=>$courier->user_id,'permissions'=>['courier']]);
        config(['vnpay.tmn_code'=>'TESTCODE','vnpay.hash_secret'=>'test-signing-key','vnpay.url'=>'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html','vnpay.return_url'=>'http://localhost:8000/vnpay/return']);
        Sanctum::actingAs($order->user);
        $paymentUrl = $this->postJson('/api/vnpay/create-payment-url',['order_id'=>$order->order_id])->assertOk()->json('payment_url');
        parse_str(parse_url($paymentUrl, PHP_URL_QUERY),$data);
        unset($data['vnp_SecureHash']);
        $data = array_merge($data,['vnp_TxnRef'=>$order->order_id.'_'.now()->timestamp,'vnp_ResponseCode'=>'00','vnp_TransactionStatus'=>'00','vnp_TransactionNo'=>'123456789','vnp_PayDate'=>now()->format('YmdHis')]);
        ksort($data);
        $data['vnp_SecureHash']=hash_hmac('sha512',http_build_query($data,'','&',PHP_QUERY_RFC1738),'test-signing-key');
        $this->getJson('/api/vnpay/ipn?'.http_build_query($data))->assertOk()->assertJsonPath('RspCode','00');
        $settledBill = Bill::where('order_id',$order->order_id)->firstOrFail();
        $this->assertNotNull($settledBill->payment_confirmed_at);
        $this->assertSame($data['vnp_TxnRef'], $settledBill->vnp_txn_ref);
        $this->assertSame('waiting_approval',$delivery->fresh()->delivery_status);
        $this->assertSame('paid',$delivery->fresh()->D_payment_status);
        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/dishes/'.$dish->dish_id.'/toggle-status')->assertOk();
        $delete = '/api/admin/dishes/'.$dish->dish_id;
        $workflow = '/api/admin/deliveries/'.$delivery->delivery_id.'/workflow';
        $this->deleteJson($delete)->assertConflict()->assertJsonPath('code','dish_has_open_orders');
        $this->postJson($workflow,['action'=>'accept'])->assertOk();
        $this->assertSame('scheduled',$delivery->fresh()->delivery_status);
        $this->deleteJson($delete)->assertConflict();
        $this->startKitchen($order,$admin,$kitchen);
        Sanctum::actingAs($admin);
        $this->postJson($workflow,['action'=>'prep_start'])->assertOk();
        $this->deleteJson($delete)->assertConflict();
        $this->finishKitchen($order,$kitchen);
        Sanctum::actingAs($admin);
        $this->postJson($workflow,['action'=>'ready'])->assertOk();
        $this->deleteJson($delete)->assertConflict();
        $this->claimForCourier($delivery,$admin,$courier);
        Sanctum::actingAs($admin);
        $this->postJson($workflow,['action'=>'start_delivery'])->assertOk();
        $this->deleteJson($delete)->assertConflict();
        Sanctum::actingAs($courier);
        $this->postJson('/api/courier/deliveries/'.$delivery->delivery_id.'/arrived')->assertOk();
        Sanctum::actingAs($admin);
        $this->postJson($workflow,['action'=>'confirm_arrival'])->assertOk();
        $this->deleteJson($delete)->assertConflict();
        Sanctum::actingAs($order->user);
        $this->postJson('/api/deliveries/'.$delivery->delivery_id.'/confirm-received')->assertOk();
        $this->assertSame('completed',$delivery->fresh()->delivery_status);
        Sanctum::actingAs($admin);
        $this->deleteJson($delete)->assertOk();
        $this->assertSoftDeleted('dishes',['dish_id'=>$dish->dish_id]);
        $this->assertSame($dish->dish_id,$order->items->first()->fresh()->dish->dish_id);
        Sanctum::actingAs($order->user);
        $this->getJson('/api/my-bills')->assertOk()->assertJsonFragment(['dish_id'=>$dish->dish_id,'delivery_status'=>'completed']);
        Http::assertNothingSent();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04 10:00:00');
        Mail::fake();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function deliveryWorkflowFixture(string $id): array
    {
        [$order,$ingredient] = $this->orderWithReservedIngredient($id, reserve: false);
        Bill::create(['bill_id' => 'B-'.$id, 'order_id' => $id, 'user_id' => $order->user_id, 'total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now()]);
        $admin = User::factory()->create(['role' => 'admin']);
        $kitchen = User::factory()->create(['role' => 'kitchen']);
        $courier = User::factory()->create(['role' => 'staff']);
        UserOrderTaskPermission::create(['user_id' => $courier->user_id, 'permissions' => ['courier']]);
        $delivery = Delivery::create(['delivery_id' => 'D-'.$id, 'order_id' => $id, 'address' => 'Test Road', 'D_payment_status' => 'paid', 'delivery_status' => 'waiting_approval', 'estimated_duration_minutes' => 20]);

        return [$order, $delivery, $admin, $kitchen, $courier, $ingredient];
    }

    private function startKitchen(Order $order, User $admin, User $kitchen): void
    {
        Bill::firstOrCreate(['order_id' => $order->order_id], ['bill_id' => 'B-'.$order->order_id, 'user_id' => $order->user_id, 'total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now()]);
        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/kitchen-orders/dispatch')->assertOk()->assertJsonFragment(['order_ids' => [$order->order_id]]);
        Sanctum::actingAs($kitchen);
        $this->postJson('/api/kitchen/orders/accept-all')->assertOk()->assertJsonFragment(['accepted_order_ids' => [$order->order_id]]);
    }

    private function finishKitchen(Order $order, User $kitchen): void
    {
        Sanctum::actingAs($kitchen);
        foreach ($order->items as $item) {
            for ($i = 0; $i < $item->quantity; $i++) {
                $this->postJson("/api/kitchen/orders/{$order->order_id}/items/{$item->order_item_id}/prepared")->assertOk();
            }
        }
        $this->postJson("/api/kitchen/orders/{$order->order_id}/complete")->assertOk();
    }

    private function prepareDelivery(Order $order, Delivery $delivery, User $admin, User $kitchen): void
    {
        Sanctum::actingAs($admin);
        $url = "/api/admin/deliveries/{$delivery->delivery_id}/workflow";
        $this->postJson($url, ['action' => 'accept'])->assertOk();
        $this->startKitchen($order, $admin, $kitchen);
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'prep_start'])->assertOk();
        $this->finishKitchen($order, $kitchen);
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'ready'])->assertOk();
    }

    private function claimForCourier(Delivery $delivery, User $admin, User $courier): void
    {
        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/deliveries/dispatch-all')->assertOk();
        Sanctum::actingAs($courier);
        $this->postJson("/api/courier/deliveries/{$delivery->delivery_id}/claim")->assertOk();
    }

    private function signedRefundResponse(string $orderId, string $txnRef, string $secret): array
    {
        $payload = [
            'vnp_ResponseId' => 'RESP-BOOKING-1', 'vnp_Command' => 'refund', 'vnp_ResponseCode' => '00',
            'vnp_Message' => 'Refund request accepted', 'vnp_TmnCode' => 'TESTCODE', 'vnp_TxnRef' => $txnRef,
            'vnp_Amount' => '100000', 'vnp_BankCode' => 'NCB', 'vnp_PayDate' => now()->format('YmdHis'),
            'vnp_TransactionNo' => '998877', 'vnp_TransactionType' => '02', 'vnp_TransactionStatus' => '06',
            'vnp_OrderInfo' => 'Refund order ' . $orderId,
        ];
        $payload['vnp_SecureHash'] = hash_hmac('sha512', implode('|', array_values($payload)), $secret);
        return $payload;
    }

    private function orderWithReservedIngredient(string $orderId, string $type = 'delivery', bool $reserve = true): array
    {
        $customer = User::create(['username' => "customer-{$orderId}", 'email' => "{$orderId}@example.test"]);
        $order = Order::create(['order_id' => $orderId, 'user_id' => $customer->user_id, 'order_type' => $type, 'subtotal_price' => 1000]);
        $typeRow = DishType::create(['type_name' => "type-{$orderId}", 'supports_tiered_portions' => false]);
        $dish = Dish::create(['dish_name' => "Dish {$orderId}", 'image_url' => '00.jpg', 'type_id' => $typeRow->type_id, 'price' => 1000]);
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
        if ($reserve) Stock::reserveForOrder($order, today()->toDateString());

        return [$order, $ingredient];
    }
}
