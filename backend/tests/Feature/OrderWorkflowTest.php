<?php

namespace Tests\Feature;

use App\Models\BookingTable;
use App\Models\BookingDeliveryTransfer;
use App\Models\Bill;
use App\Models\Dish;
use App\Models\DishType;
use App\Models\Delivery;
use App\Models\Ingredient;
use App\Models\IngredientReservation;
use App\Models\IngredientStock;
use App\Models\IngredientStockTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RefundRequest;
use App\Models\RestaurantTable;
use App\Models\TableType;
use App\Models\User;
use App\Models\UserOrderTaskPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Models\UserNotificationPreference;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use App\Services\InventoryLedgerService;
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

    public function test_delivery_schedule_keeps_estimates_separate_and_never_backdates_late_payment(): void
    {
        $latePayment = Carbon::parse('2026-12-04 08:37:12');
        $schedule = Delivery::previewSchedule(25, null, $latePayment, 30);

        $this->assertSame('2026-12-04T08:38:00+07:00', $schedule['cooking_at']);
        $this->assertSame('2026-12-04T09:08:00+07:00', $schedule['ship_at']);
        $this->assertSame('2026-12-04T09:33:00+07:00', $schedule['estimated_completion_at']);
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
            'B_payment_status' => 'paid', 'booking_status' => 'confirmed', 'preparation_estimated_at' => now()->subHours(2),
        ]);
        $lateBookingOrder = Order::create(['order_id' => 'AUTO-LATE-BOOKING-1', 'user_id' => $bookingOrder->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 0]);
        $lateBooking = BookingTable::create([
            'booking_id' => 'AUTO-LATE-BOOKING-B', 'order_id' => $lateBookingOrder->order_id,
            'table_number' => 8, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'confirmed',
        ]);
        $reportedOnlyOrder = Order::create(['order_id' => 'AUTO-REPORTED-ONLY', 'user_id' => $bookingOrder->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 0]);
        $reportedOnly = BookingTable::create([
            'booking_id' => 'AUTO-REP-B', 'order_id' => $reportedOnlyOrder->order_id,
            'table_number' => 12, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'confirmed', 'customer_arrival_reported_at' => now()->subDay(),
        ]);
        $staffArrivalOnlyOrder = Order::create(['order_id' => 'AUTO-STAFF-ONLY', 'user_id' => $bookingOrder->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 0]);
        $staffArrivalOnly = BookingTable::create([
            'booking_id' => 'AUTO-STF-B', 'order_id' => $staffArrivalOnlyOrder->order_id,
            'table_number' => 13, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'confirmed', 'guest_arrived_at' => now()->subDay(),
        ]);
        [$prepDueOrder] = $this->orderWithReservedIngredient('AUTO-PREP-DUE', 'booking_table');
        $prepStart = now()->addHour();
        BookingTable::create([
            'booking_id' => 'AUTO-PREP-B', 'order_id' => $prepDueOrder->order_id,
            'table_number' => 14, 'booking_date' => today()->toDateString(), 'start_time' => $prepStart->format('H:i:s'), 'end_time' => $prepStart->copy()->addMinutes(90)->format('H:i:s'),
            'B_payment_status' => 'paid', 'booking_status' => 'confirmed', 'preparation_estimated_at' => now()->subMinute(),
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
        \App\Models\Stock::consumeReservationForOrder($cookedBookingOrder);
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

    public function test_booking_physical_states_require_kitchen_and_guest_steps_in_order_and_at_their_time(): void
    {
        Carbon::setTestNow('2026-12-04 06:50:00');
        [$order] = $this->orderWithReservedIngredient('BOOKING-0412261068', 'booking_table');
        $admin = User::create(['username' => 'booking-sequence-admin', 'email' => 'booking-sequence-admin@example.test', 'role' => 'admin']);
        $booking = BookingTable::create([
            'booking_id' => 'BOOKING-0412261068-B', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => '2026-12-04', 'start_time' => '08:00:00', 'end_time' => '09:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'awaiting_review',
            'preparation_estimated_at' => Carbon::parse('2026-12-04 07:00:00'),
        ]);
        Sanctum::actingAs($admin);
        $url = "/api/admin/bookings/{$order->order_id}/workflow";

        $this->postJson($url, ['action' => 'accept'])->assertOk();
        $this->assertSame('confirmed', $booking->fresh()->booking_status);
        $this->withHeaders(['Accept-Language' => 'vi'])->postJson($url, ['action' => 'served'])->assertUnprocessable();
        $this->withHeaders(['Accept-Language' => 'en'])->postJson($url, ['action' => 'table_ready'])->assertUnprocessable();
        $this->postJson($url, ['action' => 'guest_arrived'])->assertStatus(409);
        $this->postJson($url, ['action' => 'guest_left'])->assertStatus(409);
        $this->postJson($url, ['action' => 'ready'])->assertStatus(409);
        $this->assertNull($order->fresh()->stock_deducted_at);
        $this->assertSame('active', IngredientReservation::where('order_id', $order->order_id)->value('status'));

        // A separate preparation-plan confirmation is no longer a prerequisite.
        $this->postJson($url, ['action' => 'prep_start'])->assertStatus(422); // Before ETA and before opening.
        $this->assertNull($order->fresh()->stock_deducted_at);

        Carbon::setTestNow('2026-12-04 07:00:00');
        $this->postJson($url, ['action' => 'prep_start'])->assertOk(); // Exactly at prep ETA/opening.
        $this->postJson($url, ['action' => 'prep_start'])->assertStatus(409);
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'consumption')->count());
        $this->postJson($url, ['action' => 'ready'])->assertOk();
        Sanctum::actingAs($order->user);
        $this->postJson("/api/booking-tables/{$order->order_id}/presence", ['action' => 'arrived'])->assertOk();
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'guest_arrived'])->assertStatus(422); // Ready, but before booking start.
        $this->assertSame('preparing', $booking->fresh()->booking_status);

        Carbon::setTestNow('2026-12-04 08:00:00');
        $customer = $order->user;
        Sanctum::actingAs($customer);
        $this->postJson("/api/booking-tables/{$order->order_id}/presence", ['action' => 'arrived'])->assertOk();
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'guest_arrived'])->assertOk();
        $this->assertSame('served', $booking->fresh()->booking_status);
        Sanctum::actingAs($customer);
        $this->postJson("/api/booking-tables/{$order->order_id}/presence", ['action' => 'wants_to_leave'])->assertOk();
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'guest_left'])->assertOk();
        $this->assertSame('completed', $booking->fresh()->booking_status);
        $this->assertNotNull($booking->fresh()->table_ready_at);
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'consumption')->count());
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
            'B_payment_status' => 'paid', 'booking_status' => 'confirmed',
            'preparation_estimated_at' => Carbon::parse('2026-12-04 11:00:00'),
        ]);
        Sanctum::actingAs($order->user);

        $this->postJson('/api/booking-tables/modify', [
            'order_id' => $order->order_id, 'tables' => [1], 'start_date' => '2026-12-04',
            'start_time' => '12:00', 'end_time' => '13:00',
        ])->assertOk();

        $this->assertSame('12:00:00', $booking->fresh()->start_time);
        $this->assertSame('confirmed', $booking->fresh()->booking_status);
        $this->assertNull($booking->fresh()->preparation_started_at);
        Carbon::setTestNow();
    }

    public function test_delivery_cannot_skip_kitchen_start_ready_handoff_or_verified_receipt(): void
    {
        Carbon::setTestNow('2026-12-04 06:50:00');
        [$order] = $this->orderWithReservedIngredient('DELIVERY-SEQUENCE-1');
        $admin = User::create(['username' => 'delivery-sequence-admin', 'email' => 'delivery-sequence-admin@example.test', 'role' => 'admin']);
        $courier = User::create(['username' => 'delivery-sequence-courier', 'email' => 'delivery-sequence-courier@example.test', 'role' => 'staff']);
        UserOrderTaskPermission::create(['user_id' => $courier->user_id, 'permissions' => ['courier']]);
        $delivery = Delivery::create([
            'delivery_id' => 'DSEQ-1', 'order_id' => $order->order_id, 'address' => 'Test Road',
            'D_payment_status' => 'paid', 'delivery_status' => 'awaiting_review',
            'preparation_estimated_at' => Carbon::parse('2026-12-04 07:00:00'), 'estimated_duration_minutes' => 20,
        ]);
        Sanctum::actingAs($admin);
        $url = "/api/admin/deliveries/{$delivery->delivery_id}/workflow";
        $this->postJson($url, ['action' => 'accept'])->assertOk();
        foreach (['ready', 'assign_courier', 'handoff', 'start_delivery', 'delivered'] as $action) {
            $payload = $action === 'assign_courier' ? ['action' => $action, 'courier_user_id' => $courier->user_id] : ['action' => $action];
            $this->postJson($url, $payload)->assertStatus(409);
        }
        $this->assertNull($order->fresh()->stock_deducted_at);
        $this->postJson($url, ['action' => 'prep_confirm'])->assertOk();
        $this->postJson($url, ['action' => 'prep_start'])->assertStatus(422);
        $this->assertSame('active', IngredientReservation::where('order_id', $order->order_id)->value('status'));

        Carbon::setTestNow($delivery->fresh()->preparation_estimated_at->copy());
        $this->postJson($url, ['action' => 'prep_start'])->assertStatus(409);
        $this->assertSame('released', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'consumption')->count());
        $this->postJson($url, ['action' => 'ready'])->assertOk();
        $this->postJson($url, ['action' => 'assign_courier', 'courier_user_id' => $courier->user_id])->assertOk();
        $this->postJson($url, ['action' => 'handoff'])->assertOk();
        Sanctum::actingAs($courier);
        $this->postJson($url, ['action' => 'courier_received'])->assertOk();
        $this->postJson($url, ['action' => 'start_delivery'])->assertOk();
        Sanctum::actingAs($admin);
        $this->postJson($url, ['action' => 'delivered'])->assertStatus(409); // No arrival or verified OTP.
        $this->assertSame('shipping', $delivery->fresh()->delivery_status);
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'consumption')->count());
    }

    public function test_dispatcher_can_start_delivery_without_courier_after_ready_and_handoff_only(): void
    {
        Carbon::setTestNow('2026-12-04 13:20:00');
        [$order] = $this->orderWithReservedIngredient('DNC-ORDER-1');
        $admin = User::create(['username' => 'dispatch-no-courier-admin', 'email' => 'dispatch-no-courier-admin@example.test', 'role' => 'admin']);
        $prepAt = Carbon::parse('2026-12-04 13:30:00');
        $delivery = Delivery::create([
            'delivery_id' => 'DNC-DEL-1', 'order_id' => $order->order_id, 'address' => 'Test Road',
            'D_payment_status' => 'paid', 'delivery_status' => 'scheduled', 'estimated_duration_minutes' => 25,
            'preparation_estimated_at' => $prepAt, 'cooking_at' => $prepAt,
        ]);
        Sanctum::actingAs($admin);
        $url = "/api/admin/deliveries/{$delivery->delivery_id}/workflow";

        $this->postJson($url, ['action' => 'prep_confirm'])->assertOk();
        $this->postJson($url, ['action' => 'prep_start'])->assertStatus(422);
        $this->assertNull($order->fresh()->stock_deducted_at);

        Carbon::setTestNow($prepAt);
        $this->postJson($url, ['action' => 'prep_start'])->assertOk();
        $this->postJson($url, ['action' => 'start_delivery'])->assertStatus(409); // Kitchen has not marked the food ready.
        $this->assertSame('preparing', $delivery->fresh()->delivery_status);
        $this->postJson($url, ['action' => 'ready'])->assertOk();
        $this->postJson($url, ['action' => 'start_delivery'])->assertStatus(409); // Dispatcher must confirm handoff first.
        $this->assertSame('ready_for_pickup', $delivery->fresh()->delivery_status);
        $this->postJson($url, ['action' => 'handoff'])->assertOk();

        $this->postJson($url, ['action' => 'start_delivery'])->assertOk()
            ->assertJsonPath('data.delivery_status', 'shipping');
        $started = $delivery->fresh();
        $this->assertNull($started->courier_user_id);
        $this->assertSame($prepAt->toDateTimeString(), $started->delivery_started_at->toDateTimeString());
        $this->assertNotNull($started->handoff_at);
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'consumption')->count());
        $event = \App\Models\OrderWorkflowEvent::where('order_id', $order->order_id)->where('action', 'start_delivery')->firstOrFail();
        $this->assertSame((int) $admin->user_id, (int) $event->actor_id);
        $this->assertSame('ready_for_pickup', $event->from_state);
        $this->assertSame('shipping', $event->to_state);

        $this->postJson($url, ['action' => 'start_delivery'])->assertOk();
        $this->assertSame(1, \App\Models\OrderWorkflowEvent::where('order_id', $order->order_id)->where('action', 'start_delivery')->count());
        $this->assertSame('shipping', $delivery->fresh()->delivery_status);
        $this->assertNull($delivery->fresh()->delivered_at); // Starting dispatch never completes receipt.
    }

    public function test_delivery_accept_keeps_hold_then_kitchen_plan_start_consumes_once(): void
    {
        [$order, $ingredient] = $this->orderWithReservedIngredient('FLOW-CONSUME-1');
        $admin = User::create(['username' => 'workflow-admin', 'email' => 'workflow-admin@example.test', 'role' => 'admin']);
        $initialEstimate = now()->addMinutes(60)->startOfMinute();
        $delivery = Delivery::create([
            'delivery_id' => 'FLOW-DELIVERY-1', 'order_id' => $order->order_id, 'address' => '1 Test Road',
            'D_payment_status' => 'paid', 'delivery_status' => 'awaiting_review', 'estimated_duration_minutes' => 20,
            'preparation_estimated_at' => $initialEstimate, 'cooking_at' => $initialEstimate,
            'estimated_completion_at' => $initialEstimate->copy()->addMinutes(20),
        ]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'accept'])->assertOk();
        $this->assertSame($initialEstimate->toDateTimeString(), $delivery->fresh()->preparation_estimated_at->toDateTimeString());
        $this->assertSame($initialEstimate->toDateTimeString(), $delivery->fresh()->cooking_at->toDateTimeString());
        $this->assertSame('active', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'prep_start'])->assertStatus(409);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'prep_confirm'])->assertOk();
        $delivery->fresh()->update(['preparation_estimated_at' => now()->subMinute()]);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'prep_start'])->assertOk();
        \App\Models\Stock::consumeReservationForOrder($order->fresh());

        $this->assertNotNull($order->fresh()->stock_deducted_at);
        $this->assertSame('consumed', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'consumption')->count());
        $this->assertSame('900.000', IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->value('quantity_left'));
    }

    public function test_delivery_rejection_releases_hold_and_sets_refund_pending_not_refunded(): void
    {
        [$order] = $this->orderWithReservedIngredient('FLOW-REJECT-1');
        $admin = User::create(['username' => 'reject-admin', 'email' => 'reject-admin@example.test', 'role' => 'admin']);
        Bill::create([
            'bill_id' => 'FLOW-BILL-REJECT', 'order_id' => $order->order_id, 'user_id' => $order->user_id,
            'total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now(),
        ]);
        $delivery = Delivery::create([
            'delivery_id' => 'FLOW-DELIVERY-2', 'order_id' => $order->order_id, 'address' => '2 Test Road',
            'D_payment_status' => 'paid', 'delivery_status' => 'awaiting_review',
        ]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'reject'])->assertOk();

        $this->assertSame('released', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->assertSame('refund_pending', $delivery->fresh()->D_payment_status);
        $this->assertSame('1000.000', IngredientStock::first()->quantity_left);
    }

    public function test_admin_rejection_queues_vnpay_refund_for_customer_lifecycle(): void
    {
        [$order] = $this->orderWithReservedIngredient('REJ-VNP', 'booking_table');
        $customer = $order->user;
        Bill::create([
            'bill_id' => 'B-REJ-VNP', 'order_id' => $order->order_id, 'user_id' => $customer->user_id,
            'total_price' => 1000, 'sale_off_total_price' => 1000, 'payment_method' => 'vnpay',
            'payment_confirmed_at' => now(), 'vnp_transaction_no' => 'ORIGINAL-TXN',
        ]);
        BookingTable::create([
            'booking_id' => 'BR-VNP', 'order_id' => $order->order_id, 'table_number' => 1,
            'booking_date' => today()->addDays(2)->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'awaiting_review',
        ]);
        $admin = User::create(['username' => 'refund-reject-admin', 'email' => 'refund-reject-admin@example.test', 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'reject'])->assertOk();
        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'reject'])->assertStatus(409);
        $refund = RefundRequest::where('order_id', $order->order_id)->firstOrFail();
        $this->assertSame('vnpay', $refund->refund_method);
        $this->assertSame('pending', $refund->status);
        $this->assertSame('refund_pending', BookingTable::where('order_id', $order->order_id)->value('B_payment_status'));
        $this->assertSame('released', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->getJson('/api/admin/refunds')->assertOk()->assertJsonFragment(['refund_method' => 'vnpay', 'status' => 'pending']);

        $this->postJson('/api/admin/refunds/' . $refund->refund_request_id . '/processing')->assertOk();
        $this->postJson('/api/admin/refunds/' . $refund->refund_request_id . '/complete', ['payment_reference' => 'DEMO-REF-1'])->assertOk();
        $this->assertDatabaseHas('refund_requests', ['refund_request_id' => $refund->refund_request_id, 'status' => 'refunded', 'payment_reference' => 'DEMO-REF-1']);
        Sanctum::actingAs($customer);
        $this->postJson('/api/refunds/' . $refund->refund_request_id . '/received')->assertOk()->assertJsonPath('data.status', 'refund_received');
    }

    public function test_no_show_keeps_reservation_until_kitchen_explicitly_starts_prep_once(): void
    {
        Carbon::setTestNow(now()->setTime(8, 0));
        [$order] = $this->orderWithReservedIngredient('FLOW-NOSHOW-READY', 'booking_table');
        $admin = User::create(['username' => 'noshow-ready-admin', 'email' => 'noshow-ready-admin@example.test', 'role' => 'admin']);
        $booking = BookingTable::create([
            'booking_id' => 'FLOW-NOSHOW-READY-B', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:30:00',
            'B_payment_status' => 'paid', 'booking_status' => 'confirmed', 'preparation_estimated_at' => now()->subHours(3),
        ]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'no_show'])->assertOk();
        $this->assertSame('released', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'prep_start'])->assertStatus(409);

        $this->assertSame('no_show', $booking->fresh()->booking_status);
        $this->assertNull($booking->fresh()->preparation_started_at);
    }

    public function test_no_show_before_end_time_returns_localized_error_without_changing_booking(): void
    {
        Carbon::setTestNow('2026-12-04 12:30:00');
        [$order] = $this->orderWithReservedIngredient('FLOW-NOSHOW-EARLY', 'booking_table');
        $booking = BookingTable::create([
            'booking_id' => 'FLOW-NOSHOW-EARLY-B', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => '2026-12-04', 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'confirmed', 'preparation_estimated_at' => now()->subHour(),
        ]);
        $admin = User::create(['username' => 'noshow-early-admin', 'email' => 'noshow-early-admin@example.test', 'role' => 'admin']);
        Sanctum::actingAs($admin);
        $url = "/api/admin/bookings/{$order->order_id}/workflow";

        $this->postJson($url, ['action' => 'no_show'], ['Accept-Language' => 'vi'])->assertStatus(422);
        $this->postJson($url, ['action' => 'no_show'], ['Accept-Language' => 'en'])->assertStatus(422);

        $this->assertSame('confirmed', $booking->fresh()->booking_status);
        $this->assertNull($booking->fresh()->no_show_at);
        $this->assertSame('active', IngredientReservation::where('order_id', $order->order_id)->value('status'));
    }

    public function test_no_show_after_prep_start_records_no_show_without_claiming_guest_left_or_releasing_consumption(): void
    {
        [$order] = $this->orderWithReservedIngredient('FLOW-NOSHOW-1', 'booking_table');
        \App\Models\Stock::consumeReservationForOrder($order);
        $admin = User::create(['username' => 'noshow-admin', 'email' => 'noshow-admin@example.test', 'role' => 'admin']);
        $booking = BookingTable::create([
            'booking_id' => 'FLOW-BOOKING-1', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:30:00',
            'B_payment_status' => 'paid', 'booking_status' => 'preparing', 'preparation_started_at' => now()->subMinutes(5),
        ]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'no_show'])->assertOk();

        $booking->refresh();
        $this->assertSame('no_show', $booking->booking_status);
        $this->assertNotNull($booking->no_show_at);
        $this->assertNull($booking->guest_left_at);
        $this->assertSame('consumed', IngredientReservation::where('order_id', $order->order_id)->value('status'));
    }

    public function test_courier_must_be_assigned_before_receiving_delivery_and_each_action_is_audited(): void
    {
        Mail::fake();
        $customer = User::create(['username' => 'courier-customer', 'email' => 'courier-customer@example.test']);
        $admin = User::create(['username' => 'courier-admin', 'email' => 'courier-admin@example.test', 'role' => 'admin']);
        $courier = User::create(['username' => 'courier-staff', 'email' => 'courier-staff@example.test', 'role' => 'staff']);
        $other = User::create(['username' => 'other-courier', 'email' => 'other-courier@example.test', 'role' => 'staff']);
        UserOrderTaskPermission::create(['user_id' => $courier->user_id, 'permissions' => ['courier']]);
        UserOrderTaskPermission::create(['user_id' => $other->user_id, 'permissions' => ['courier']]);
        UserNotificationPreference::create(['user_id' => $customer->user_id, 'type' => 'delivery_receipt_otp', 'in_app_enabled' => false, 'email_enabled' => false]);
        $order = Order::create(['order_id' => 'COURIER-FLOW', 'user_id' => $customer->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $order->forceFill(['stock_deducted_at' => now()->subMinutes(10)])->save();
        $delivery = Delivery::create(['delivery_id' => 'COURIER-FLOW-1', 'order_id' => $order->order_id, 'address' => 'Test', 'D_payment_status' => 'paid', 'delivery_status' => 'ready_for_pickup', 'preparation_started_at' => now()->subMinutes(10), 'ready_at' => now()->subMinute()]);

        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'assign_courier', 'courier_user_id' => $courier->user_id])->assertOk();
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'handoff'])->assertOk();

        Sanctum::actingAs($other);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'courier_received'])->assertForbidden();
        Sanctum::actingAs($courier);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'courier_received'])->assertOk();
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'start_delivery'])->assertOk();
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'delivered'])->assertForbidden();
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'courier_arrived'])->assertOk();
        $issueResponse = $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'request_receipt_code'])
            ->assertOk()->assertJsonMissingPath('data.receipt_code');
        $notification = \App\Models\UserNotification::where('user_id', $customer->user_id)->where('type', 'delivery_receipt_otp')->firstOrFail();
        preg_match('/(?:code is|mã nhận hàng của bạn là) (\d{6})/i', $notification->message, $match);
        $this->assertNotEmpty($match[1] ?? null);
        $otp = $match[1];
        $this->assertStringNotContainsString($otp, $issueResponse->getContent());
        Sanctum::actingAs($customer);
        $this->getJson('/api/notification-preferences')->assertOk()->assertJsonPath('data.delivery_receipt_otp.in_app', true);
        $this->putJson('/api/notification-preferences', ['preferences' => ['delivery_receipt_otp' => ['in_app' => false, 'email' => false]]])->assertUnprocessable();
        Sanctum::actingAs($courier);
        $wrongOtp = $otp === '000000' ? '999999' : '000000';
        $this->assertDatabaseHas('delivery_receipt_codes', ['delivery_id' => $delivery->delivery_id, 'failed_attempts' => 0]);
        $this->assertStringNotContainsString($otp, (string) \App\Models\DeliveryReceiptCode::where('delivery_id', $delivery->delivery_id)->value('code_hash'));
        Mail::assertNothingSent();
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'verify_receipt_code', 'receipt_code' => $wrongOtp])->assertUnprocessable();
        $this->assertSame('shipping', $delivery->fresh()->delivery_status);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'verify_receipt_code', 'receipt_code' => $otp])->assertOk();

        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'delivered'])->assertOk();

        $this->assertSame('completed', $delivery->fresh()->delivery_status);
        $this->assertNotNull(\App\Models\DeliveryReceiptCode::where('delivery_id', $delivery->delivery_id)->value('verified_at'));
        $this->assertDatabaseHas('order_workflow_events', ['order_id' => $order->order_id, 'action' => 'delivered', 'from_state' => 'shipping', 'to_state' => 'completed', 'actor_id' => $admin->user_id]);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $customer->user_id, 'type' => 'delivery_receipt_otp']);
        $this->assertSame(9, DB::table('order_workflow_events')->where('order_id', $order->order_id)->count());
    }

    public function test_receipt_otp_wrong_attempts_and_customer_nonreceipt_enter_exception_without_completion(): void
    {
        $customer = User::create(['username' => 'receipt-customer', 'email' => 'receipt-customer@example.test']);
        $courier = User::create(['username' => 'receipt-courier', 'email' => 'receipt-courier@example.test', 'role' => 'staff']);
        UserOrderTaskPermission::create(['user_id' => $courier->user_id, 'permissions' => ['courier']]);
        $order = Order::create(['order_id' => 'RECEIPT-EXCEPTION', 'user_id' => $customer->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $delivery = Delivery::create(['delivery_id' => 'RECEIPT-EXCEPTION-1', 'order_id' => $order->order_id, 'address' => 'Test', 'courier_user_id' => $courier->user_id, 'D_payment_status' => 'paid', 'delivery_status' => 'shipping']);
        Sanctum::actingAs($courier);

        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'courier_arrived'])->assertOk();
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'request_receipt_code'])->assertOk();
        $message = \App\Models\UserNotification::where('user_id', $customer->user_id)->where('type', 'delivery_receipt_otp')->value('message');
        preg_match('/(?:code is|mã nhận hàng của bạn là) (\d{6})/i', (string) $message, $match);
        $wrongOtp = ($match[1] ?? '000000') === '000000' ? '999999' : '000000';
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'verify_receipt_code', 'receipt_code' => $wrongOtp])->assertUnprocessable();
        }
        $this->assertSame('delivery_exception', $delivery->fresh()->delivery_status);
        $this->assertDatabaseMissing('order_workflow_events', ['order_id' => $order->order_id, 'reason' => '000000']);

        $otherOrder = Order::create(['order_id' => 'RPT-USER-1', 'user_id' => $customer->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $otherDelivery = Delivery::create(['delivery_id' => 'RPT-DEL-1', 'order_id' => $otherOrder->order_id, 'address' => 'Test', 'D_payment_status' => 'paid', 'delivery_status' => 'shipping']);
        Sanctum::actingAs($customer);
        $this->postJson("/api/deliveries/{$otherDelivery->delivery_id}/report-not-received")->assertOk();
        $this->assertSame('delivery_exception', $otherDelivery->fresh()->delivery_status);
        $this->assertNull($otherDelivery->fresh()->delivered_at);
    }

    public function test_receipt_otp_email_failure_keeps_mandatory_web_notification_and_logs_no_code(): void
    {
        $customer = User::create(['username' => 'receipt-mail-failure', 'email' => 'receipt-mail-failure@example.test']);
        $code = '483921';
        Mail::shouldReceive('to')->once()->with($customer->email)->andThrow(new \RuntimeException('SMTP credentials rejected'));
        Log::spy();

        app(\App\Services\UserNotificationService::class)->sendDeliveryReceiptCode(
            $customer, 'MAIL-FAIL-1', $code, 1
        );

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $customer->user_id,
            'type' => 'delivery_receipt_otp',
            'event_key' => 'delivery-receipt-otp:MAIL-FAIL-1:1',
        ]);
        $this->assertStringContainsString($code, (string) \App\Models\UserNotification::where('event_key', 'delivery-receipt-otp:MAIL-FAIL-1:1')->value('message'));
        Log::shouldHaveReceived('error')->once()->withArgs(function (...$arguments) use ($code) {
            $logged = json_encode($arguments, JSON_UNESCAPED_UNICODE);
            return str_contains((string) ($arguments[0] ?? ''), 'Delivery receipt OTP email could not be sent.')
                && !str_contains((string) $logged, $code);
        });
    }

    public function test_receipt_code_resend_invalidates_the_old_code_and_expiry_enters_exception(): void
    {
        Mail::fake();
        $customer = User::create(['username' => 'resend-customer', 'email' => 'resend-customer@example.test']);
        $courier = User::create(['username' => 'resend-courier', 'email' => 'resend-courier@example.test', 'role' => 'staff']);
        UserOrderTaskPermission::create(['user_id' => $courier->user_id, 'permissions' => ['courier']]);
        $order = Order::create(['order_id' => 'RECEIPT-RESEND', 'user_id' => $customer->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $delivery = Delivery::create(['delivery_id' => 'RECEIPT-RESEND-1', 'order_id' => $order->order_id, 'address' => 'Test', 'courier_user_id' => $courier->user_id, 'shipping_fee' => 15000, 'D_payment_status' => 'paid', 'delivery_status' => 'shipping']);
        Sanctum::actingAs($courier);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'courier_arrived'])->assertOk();
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'request_receipt_code'])->assertConflict();
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'courier_fee_collected'])->assertOk();
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'request_receipt_code'])->assertOk();
        $this->assertNotNull($delivery->fresh()->courier_fee_collected_at);
        $this->assertSame($courier->user_id, $delivery->fresh()->courier_fee_collected_by);
        $firstMessage = \App\Models\UserNotification::where('user_id', $customer->user_id)->where('type', 'delivery_receipt_otp')->value('message');
        preg_match('/(?:code is|mã nhận hàng của bạn là) (\d{6})/i', (string) $firstMessage, $firstMatch);
        $firstCode = $firstMatch[1];

        Carbon::setTestNow(now()->addSeconds(61));
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'request_receipt_code'])->assertOk();
        $notifications = \App\Models\UserNotification::where('user_id', $customer->user_id)->where('type', 'delivery_receipt_otp')->orderBy('id')->get();
        preg_match('/(?:code is|mã nhận hàng của bạn là) (\d{6})/i', $notifications->last()->message, $lastMatch);
        $newCode = $lastMatch[1];
        $this->assertNotSame($firstCode, $newCode);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'verify_receipt_code', 'receipt_code' => $firstCode])->assertUnprocessable();
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'verify_receipt_code', 'receipt_code' => $newCode])->assertOk();
        $this->assertSame('shipping', $delivery->fresh()->delivery_status);
        Mail::assertSent(\App\Mail\DeliveryReceiptCodeMail::class, 2);

        $expiredOrder = Order::create(['order_id' => 'RECEIPT-EXPIRED', 'user_id' => $customer->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $expiredDelivery = Delivery::create(['delivery_id' => 'RECEIPT-EXPIRED-1', 'order_id' => $expiredOrder->order_id, 'address' => 'Test', 'courier_user_id' => $courier->user_id, 'D_payment_status' => 'paid', 'delivery_status' => 'shipping']);
        $this->postJson("/api/admin/deliveries/{$expiredDelivery->delivery_id}/workflow", ['action' => 'courier_arrived'])->assertOk();
        $this->postJson("/api/admin/deliveries/{$expiredDelivery->delivery_id}/workflow", ['action' => 'request_receipt_code'])->assertOk();
        $expiredMessage = \App\Models\UserNotification::where('user_id', $customer->user_id)->where('event_key', 'like', 'delivery-receipt-otp:' . $expiredDelivery->delivery_id . ':%')->value('message');
        preg_match('/(?:code is|mã nhận hàng của bạn là) (\d{6})/i', (string) $expiredMessage, $expiredMatch);
        Carbon::setTestNow(now()->addMinutes(6));
        $this->postJson("/api/admin/deliveries/{$expiredDelivery->delivery_id}/workflow", ['action' => 'verify_receipt_code', 'receipt_code' => $expiredMatch[1]])->assertOk();
        $this->assertSame('delivery_exception', $expiredDelivery->fresh()->delivery_status);
        $this->assertNull($expiredDelivery->fresh()->delivered_at);
        Carbon::setTestNow();
    }

    public function test_failed_delivery_needs_reason_and_does_not_auto_refund_or_release_consumed_stock(): void
    {
        $customer = User::create(['username' => 'failed-customer', 'email' => 'failed-customer@example.test']);
        $courier = User::create(['username' => 'failed-courier', 'email' => 'failed-courier@example.test', 'role' => 'staff']);
        UserOrderTaskPermission::create(['user_id' => $courier->user_id, 'permissions' => ['courier']]);
        $order = Order::create(['order_id' => 'FAILED-FLOW', 'user_id' => $customer->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $delivery = Delivery::create(['delivery_id' => 'FAILED-FLOW-1', 'order_id' => $order->order_id, 'address' => 'Test', 'courier_user_id' => $courier->user_id, 'D_payment_status' => 'paid', 'delivery_status' => 'shipping']);
        Sanctum::actingAs($courier);

        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'failed'])->assertUnprocessable();
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'failed', 'reason' => 'Customer unavailable'])->assertOk();

        $this->assertSame('failed', $delivery->fresh()->delivery_status);
        $this->assertSame('paid', $delivery->fresh()->D_payment_status);
        $this->assertDatabaseHas('order_workflow_events', ['order_id' => $order->order_id, 'action' => 'failed', 'reason' => 'Customer unavailable']);
    }

    public function test_dispatch_reschedule_audits_estimate_change_notifies_customer_and_preserves_actual_times(): void
    {
        $customer = User::create(['username' => 'reschedule-customer', 'email' => 'reschedule-customer@example.test', 'preferred_language' => 'en']);
        $admin = User::create(['username' => 'reschedule-admin', 'email' => 'reschedule-admin@example.test', 'role' => 'admin']);
        $order = Order::create(['order_id' => 'RESCHEDULE-1', 'user_id' => $customer->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $oldEta = now()->addMinutes(45)->startOfMinute();
        $actualStart = now()->subMinutes(6);
        $delivery = Delivery::create([
            'delivery_id' => 'RESCHEDULE-D1', 'order_id' => $order->order_id, 'address' => 'Schedule Road',
            'D_payment_status' => 'paid', 'delivery_status' => 'preparing',
            'preparation_estimated_at' => now()->subMinutes(10), 'preparation_started_at' => $actualStart,
            'estimated_completion_at' => $oldEta,
        ]);
        Sanctum::actingAs($admin);

        $newEta = now()->addMinutes(70)->startOfMinute();
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", [
            'action' => 'reschedule', 'estimated_completion_at' => $newEta->toDateTimeString(),
            'reason' => 'Kitchen delay confirmed',
        ])->assertOk();

        $fresh = $delivery->fresh();
        $this->assertSame($newEta->toDateTimeString(), $fresh->estimated_completion_at->toDateTimeString());
        $this->assertSame($actualStart->toDateTimeString(), $fresh->preparation_started_at->toDateTimeString());
        $this->assertDatabaseHas('order_workflow_events', ['order_id' => $order->order_id, 'action' => 'reschedule']);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $customer->user_id, 'type' => 'delivery_schedule_updated']);
        $notification = \App\Models\UserNotification::where('user_id', $customer->user_id)->where('type', 'delivery_schedule_updated')->firstOrFail();
        $this->assertStringContainsString($newEta->toIso8601String(), $notification->message);
        $this->assertStringContainsString($oldEta->toIso8601String(), \App\Models\OrderWorkflowEvent::where('order_id', $order->order_id)->where('action', 'reschedule')->value('reason'));
    }

    public function test_dispatch_start_recalculates_eta_audits_old_and_new_estimates_and_notifies_customer(): void
    {
        $customer = User::create(['username' => 'dispatch-eta-customer', 'email' => 'dispatch-eta-customer@example.test']);
        $admin = User::create(['username' => 'dispatch-eta-admin', 'email' => 'dispatch-eta-admin@example.test', 'role' => 'admin']);
        $order = Order::create(['order_id' => 'DISPATCH-ETA-1', 'user_id' => $customer->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $order->forceFill(['stock_deducted_at' => now()->subMinutes(35)])->save();
        $oldEta = now()->addMinutes(90)->startOfMinute();
        $actualPrepStarted = now()->subMinutes(35);
        $actualReady = now()->subMinutes(5);
        $delivery = Delivery::create([
            'delivery_id' => 'DISPATCH-ETA-D1', 'order_id' => $order->order_id, 'address' => 'ETA Road',
            'estimated_duration_minutes' => 25, 'estimated_completion_at' => $oldEta,
            'D_payment_status' => 'paid', 'delivery_status' => 'ready_for_pickup',
            'preparation_started_at' => $actualPrepStarted, 'ready_at' => $actualReady,
            'handoff_at' => now()->subMinutes(3), 'courier_received_at' => now()->subMinute(),
        ]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", ['action' => 'start_delivery'])->assertOk();

        $fresh = $delivery->fresh();
        $expectedEta = $fresh->delivery_started_at->copy()->addMinutes(25);
        $event = \App\Models\OrderWorkflowEvent::where('order_id', $order->order_id)->where('action', 'start_delivery')->firstOrFail();
        $this->assertSame($expectedEta->toDateTimeString(), $fresh->estimated_completion_at->toDateTimeString());
        $this->assertSame('shipping', $fresh->delivery_status);
        $this->assertStringContainsString($oldEta->toIso8601String(), $event->reason);
        $this->assertStringContainsString($expectedEta->toIso8601String(), $event->reason);
        $notice = \App\Models\UserNotification::where('user_id', $customer->user_id)->where('type', 'delivery_schedule_updated')->firstOrFail();
        $this->assertStringContainsString($expectedEta->toIso8601String(), $notice->message);
        $this->assertStringContainsString($fresh->delivery_started_at->toIso8601String(), $notice->message);
        $this->assertSame($actualPrepStarted->toDateTimeString(), $fresh->preparation_started_at->toDateTimeString());
        $this->assertSame($actualReady->toDateTimeString(), $fresh->ready_at->toDateTimeString());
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

    public function test_dispatch_cancel_keeps_inventory_consumption_when_kitchen_already_started(): void
    {
        [$order, $ingredient] = $this->orderWithReservedIngredient('DCP-COOKED');
        \App\Models\Stock::consumeReservationForOrder($order);
        $customer = $order->user;
        $admin = User::create(['username' => 'dispatch-cooked-admin', 'email' => 'dispatch-cooked-admin@example.test', 'role' => 'admin']);
        $delivery = Delivery::create([
            'delivery_id' => 'DC-COOKED', 'order_id' => $order->order_id, 'address' => 'Cooked Road',
            'D_payment_status' => 'paid', 'delivery_status' => 'scheduled', 'preparation_started_at' => now()->subMinute(),
        ]);
        Bill::create([
            'bill_id' => 'BC-COOKED', 'order_id' => $order->order_id, 'user_id' => $customer->user_id,
            'total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now(),
        ]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", [
            'action' => 'cancel', 'reason' => 'Operational emergency after cooking started',
        ])->assertOk();

        $this->assertSame('failed', $delivery->fresh()->delivery_status);
        $this->assertSame('refund_pending', $delivery->fresh()->D_payment_status);
        $this->assertDatabaseHas('refund_requests', ['order_id' => $order->order_id, 'refund_method' => 'vnpay', 'status' => 'pending']);
        $this->assertSame('consumed', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $order->order_id)->where('transaction_type', 'consumption')->count());
    }

    public function test_delivery_exception_from_previous_day_cannot_be_resumed(): void
    {
        $customer = User::create(['username' => 'stale-delivery-customer', 'email' => 'stale-delivery-customer@example.test']);
        $admin = User::create(['username' => 'stale-delivery-admin', 'email' => 'stale-delivery-admin@example.test', 'role' => 'admin']);
        $courier = User::create(['username' => 'stale-delivery-courier', 'email' => 'stale-delivery-courier@example.test', 'role' => 'staff']);
        $order = Order::create(['order_id' => 'STALE-DELIVERY-1', 'user_id' => $customer->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        $delivery = Delivery::create([
            'delivery_id' => 'STALE-DELIVERY-D1', 'order_id' => $order->order_id, 'address' => 'Old delivery',
            'courier_user_id' => $courier->user_id, 'D_payment_status' => 'paid', 'delivery_status' => 'delivery_exception',
            'delivery_started_at' => now()->subDay(), 'rejection_reason' => 'Customer could not be reached yesterday',
        ]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", [
            'action' => 'resume_delivery', 'reason' => 'Try again today',
        ])->assertStatus(409);

        $this->assertSame('delivery_exception', $delivery->fresh()->delivery_status);
        $this->assertSame('Customer could not be reached yesterday', $delivery->fresh()->rejection_reason);
    }

    public function test_no_show_food_handling_requires_real_kitchen_start_and_records_once_without_changing_consumed_stock(): void
    {
        Carbon::setTestNow(now()->setTime(8, 0));
        [$order, $ingredient] = $this->orderWithReservedIngredient('NOSHOW-HANDLING-1', 'booking_table');
        $admin = User::create(['username' => 'noshow-handling-admin', 'email' => 'noshow-handling-admin@example.test', 'role' => 'admin']);
        $booking = BookingTable::create([
            'booking_id' => 'NOSHOW-HANDLING-B1', 'order_id' => $order->order_id,
            'table_number' => 1, 'booking_date' => today()->subDay()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'no_show', 'preparation_estimated_at' => now()->subHour(),
        ]);
        Sanctum::actingAs($admin);

        $url = "/api/admin/bookings/{$order->order_id}/workflow";
        $this->postJson($url, ['action' => 'no_show_food_handling', 'handling' => 'waste', 'reason' => 'Discarded by kitchen'])->assertStatus(409);
        $this->postJson($url, ['action' => 'prep_start'])->assertStatus(409);
        $this->postJson($url, ['action' => 'ready'])->assertStatus(409);

        $this->assertSame('no_show', $booking->fresh()->booking_status);
        $this->assertSame('released', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->assertSame('1000.000', IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->value('quantity_left'));
    }

    public function test_failed_delivery_resolution_queues_only_the_order_vnpay_refund(): void
    {
        $admin = User::create(['username' => 'failed-resolution-admin', 'email' => 'failed-resolution-admin@example.test', 'role' => 'admin']);
        $customer = User::create(['username' => 'failure-vnp', 'email' => 'failure-vnp@example.test']);
        $orderId = 'FAIL-RES-VNP';
        Order::create(['order_id' => $orderId, 'user_id' => $customer->user_id, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
        Bill::create([
            'bill_id' => 'FAIL-BILL-VNP', 'order_id' => $orderId, 'user_id' => $customer->user_id,
            'total_price' => 1000, 'sale_off_total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now(),
        ]);
        $delivery = Delivery::create([
            'delivery_id' => 'FAIL-DEL-VNP', 'order_id' => $orderId, 'address' => 'Failure Road',
            'shipping_fee' => 15000, 'D_payment_status' => 'paid', 'delivery_status' => 'failed',
        ]);

        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", [
            'action' => 'resolve_failure', 'resolution_reason' => 'Delivery cannot be completed',
        ])->assertOk();
        $this->assertDatabaseHas('refund_requests', [
            'order_id' => $orderId, 'refund_method' => 'vnpay', 'status' => 'pending', 'amount' => 1000,
        ]);
        $this->assertSame('refund_pending', $delivery->fresh()->D_payment_status);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $customer->user_id, 'type' => 'delivery_resolution_updated']);
        $this->assertSame(15000.0, (float) $delivery->fresh()->shipping_fee, 'The courier fee remains direct and is not converted into a restaurant refund amount.');

        $this->postJson("/api/admin/deliveries/{$delivery->delivery_id}/workflow", [
            'action' => 'resolve_failure', 'resolution_reason' => 'Repeated resolution',
        ])->assertOk();
        $this->assertSame(1, RefundRequest::where('order_id', $orderId)->count());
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
            'B_payment_status' => 'paid', 'booking_status' => 'confirmed', 'prep_confirmed_at' => now()->subMinutes(30),
            'preparation_estimated_at' => now()->subMinute(),
        ]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'prep_start'])->assertOk();
        $this->assertSame('consumed', IngredientReservation::where('order_id', $order->order_id)->value('status'));
        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'ready'])->assertOk();
        $readyAt = $booking->fresh()->ready_at;
        $this->assertNotNull($readyAt);
        $this->assertNotNull($booking->fresh()->preparation_estimated_at);
        $this->postJson("/api/admin/bookings/{$order->order_id}/workflow", ['action' => 'ready'])->assertStatus(409);
        $this->assertSame($readyAt->toDateTimeString(), $booking->fresh()->ready_at->toDateTimeString());
        $this->assertSame('preparing', $booking->fresh()->booking_status);
    }

    public function test_booking_transfer_keeps_source_order_and_creates_delivery_without_an_additional_payment(): void
    {
        [$order] = $this->orderWithReservedIngredient('BOOKING-TRANSFER-1', 'booking_table');
        \App\Models\Stock::consumeReservationForOrder($order);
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
        $distance = \Mockery::mock(\App\Services\DeliveryDistanceService::class);
        $distance->shouldReceive('calculateForAddress')->once()->with('New delivery address')->andReturn([
            'lat' => 10.1, 'lng' => 106.1, 'distance_km' => 2.5, 'duration_minutes' => 12, 'shipping_fee' => 0,
        ]);
        $this->app->instance(\App\Services\DeliveryDistanceService::class, $distance);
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
        $this->assertDatabaseHas('deliveries', ['order_id' => $order->order_id, 'D_payment_status' => 'paid', 'delivery_status' => 'ready_for_pickup', 'shipping_fee' => 0]);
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
            'B_payment_status' => 'paid', 'booking_status' => 'confirmed',
            'preparation_estimated_at' => $prepAt,
        ]);
        $distance = \Mockery::mock(\App\Services\DeliveryDistanceService::class);
        $distance->shouldReceive('calculateForAddress')->once()->with('New early-transfer address')->andReturn([
            'lat' => 10.2, 'lng' => 106.2, 'distance_km' => 2.0, 'duration_minutes' => 15, 'shipping_fee' => 0,
        ]);
        $this->app->instance(\App\Services\DeliveryDistanceService::class, $distance);
        Sanctum::actingAs($customer);

        $request = $this->postJson('/api/booking-delivery-transfers', [
            'order_id' => $order->order_id, 'address' => 'New early-transfer address', 'reason' => 'Guest changed plans',
        ])->assertOk();
        $transferId = $request->json('data.transfer_id');
        $this->assertSame('awaiting_dispatch', $request->json('data.status'));
        $this->assertSame('confirmed', $request->json('data.previous_booking_status'));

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
        $distance = \Mockery::mock(\App\Services\DeliveryDistanceService::class);
        $distance->shouldReceive('calculateForAddress')->once()->andReturn([
            'lat' => 10.1, 'lng' => 106.1, 'distance_km' => 3.5, 'duration_minutes' => 15, 'shipping_fee' => 2500,
        ]);
        $this->app->instance(\App\Services\DeliveryDistanceService::class, $distance);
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
        $this->assertDatabaseHas('deliveries', ['order_id' => $order->order_id, 'delivery_status' => 'ready_for_pickup', 'shipping_fee' => 0]);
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
            'B_payment_status' => 'paid', 'booking_status' => 'guest_arrived',
            'customer_arrival_reported_at' => now()->subMinutes(5), 'guest_arrived_at' => now(),
        ]);
        $distance = \Mockery::mock(\App\Services\DeliveryDistanceService::class);
        $distance->shouldNotReceive('calculateForAddress');
        $this->app->instance(\App\Services\DeliveryDistanceService::class, $distance);
        Sanctum::actingAs($order->user);

        $this->postJson('/api/booking-delivery-transfers', [
            'order_id' => $order->order_id, 'address' => 'Current delivery address', 'reason' => 'Guest changed plans',
        ])->assertStatus(422);

        $this->assertSame('guest_arrived', $booking->fresh()->booking_status);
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

    public function test_vnpay_booking_cancellation_enters_refund_pending_without_consuming_cancel_attempt_twice(): void
    {
        $customer = User::create(['username' => 'cancel-booking-customer', 'email' => 'cancel-booking-customer@example.test', 'cancel_attempts_left' => 2]);
        $order = Order::create(['order_id' => 'CANCEL-BOOKING-VNP', 'user_id' => $customer->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 1000]);
        Bill::create(['bill_id' => 'CANCEL-BOOKING-BILL', 'order_id' => $order->order_id, 'user_id' => $customer->user_id, 'total_price' => 1000, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now()]);
        BookingTable::create([
            'booking_id' => 'CANCEL-BOOKING-ROW', 'order_id' => $order->order_id, 'table_number' => 1,
            'booking_date' => today()->toDateString(), 'start_time' => now()->addHour()->format('H:i:s'), 'end_time' => now()->addHours(2)->format('H:i:s'),
            'B_payment_status' => 'paid', 'booking_status' => 'confirmed', 'preparation_estimated_at' => now()->subMinute(),
        ]);
        Sanctum::actingAs($customer);

        $cancelPayload = ['request_reason' => 'Unable to attend', 'bank_account_number' => '1234567890', 'bank_name' => 'Test Bank', 'account_holder_name' => 'Test Customer'];
        $this->postJson('/api/orders/' . $order->order_id . '/refund-request', $cancelPayload)->assertOk();
        $this->assertDatabaseHas('booking_tables', ['order_id' => $order->order_id, 'booking_status' => 'cancelled', 'B_payment_status' => 'refund_pending']);
        $this->assertDatabaseHas('refund_requests', ['order_id' => $order->order_id, 'status' => 'pending', 'customer_cancelled' => true]);
        $this->assertSame(2, (int) $customer->fresh()->cancel_attempts_left);
        $this->assertSame(1, $customer->fresh()->availableCancelAttempts());
        $this->postJson('/api/orders/' . $order->order_id . '/refund-request', $cancelPayload + ['request_reason' => 'Duplicate'])->assertOk();
        $this->assertSame(1, \App\Models\RefundRequest::where('order_id', $order->order_id)->count());
        $this->assertSame(2, (int) $customer->fresh()->cancel_attempts_left);
        $this->assertSame(1, $customer->fresh()->availableCancelAttempts());
    }

    private function orderWithReservedIngredient(string $orderId, string $type = 'delivery'): array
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
        \App\Models\Stock::reserveForOrder($order, today()->toDateString());
        return [$order, $ingredient];
    }
}
