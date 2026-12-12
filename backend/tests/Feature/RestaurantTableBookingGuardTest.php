<?php

namespace Tests\Feature;

use App\Models\BookingTable;
use App\Models\Bill;
use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\TableType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RestaurantTableBookingGuardTest extends TestCase
{
    use RefreshDatabase;

    private function createTable(): RestaurantTable
    {
        $type = TableType::create(['table_type_name' => 'Guard table', 'capacity' => 5]);
        return RestaurantTable::create([
            'table_number' => 12, 'table_type_id' => $type->table_type_id,
            'floor' => 0, 'zone_code' => 'A', 'map_x' => 0, 'map_y' => 0,
        ]);
    }

    private function signInAsAdmin(): void
    {
        Sanctum::actingAs(User::create([
            'username' => 'table-guard-admin', 'email' => 'table-guard-admin@example.test', 'role' => 'admin',
        ]));
    }

    private function createBooking(RestaurantTable $table, string $status, string $date): BookingTable
    {
        $customer = User::create(['username' => 'table-guard-customer', 'email' => 'table-guard-customer@example.test']);
        $order = Order::create([
            'order_id' => 'TG-ORDER-1', 'user_id' => $customer->user_id,
            'order_type' => 'booking_table', 'subtotal_price' => 0,
        ]);
        Bill::create([
            'bill_id' => 'TG-BILL-1', 'order_id' => $order->order_id, 'user_id' => $customer->user_id,
            'total_price' => 0, 'payment_method' => 'vnpay', 'payment_confirmed_at' => now(),
        ]);

        return BookingTable::create([
            'booking_id' => 'TG-BOOKING-1', 'order_id' => $order->order_id,
            'table_number' => $table->table_number, 'restaurant_table_id' => $table->restaurant_table_id,
            'booking_date' => $date, 'start_time' => '12:00', 'end_time' => '13:00',
            'booking_status' => $status, 'B_payment_status' => 'paid',
        ]);
    }

    public function test_position_change_and_hiding_are_blocked_by_an_unfinished_booking_even_if_its_date_is_past(): void
    {
        $table = $this->createTable();
        $booking = $this->createBooking($table, 'scheduled', now()->subDay()->toDateString());
        $this->signInAsAdmin();

        $this->putJson('/api/admin/restaurant/tables/12', ['map_x' => 1, 'map_y' => 0])->assertStatus(409);
        $this->deleteJson('/api/admin/restaurant/tables', ['table_numbers' => [12]])->assertStatus(409);

        $this->assertSame(0, $table->fresh()->map_x);
        $this->assertTrue($table->fresh()->is_active);
        $this->assertSame('scheduled', $booking->fresh()->booking_status);
    }

    public function test_position_change_and_hiding_are_allowed_when_only_a_completed_booking_remains(): void
    {
        $table = $this->createTable();
        $booking = $this->createBooking($table, 'completed', now()->addDay()->toDateString());
        $this->signInAsAdmin();

        $this->putJson('/api/admin/restaurant/tables/12', ['map_x' => 1, 'map_y' => 0])->assertOk();
        $this->assertSame(1, $table->fresh()->map_x);

        $this->deleteJson('/api/admin/restaurant/tables', ['table_numbers' => [12]])->assertOk();
        $this->assertFalse($table->fresh()->is_active);
        $this->assertNull($table->fresh()->table_number);
        $this->assertSame($table->restaurant_table_id, $booking->fresh()->restaurant_table_id);
        $this->assertSame(12, $booking->fresh()->table_number);
    }

    public function test_completed_no_show_and_compensated_bookings_release_the_table_immediately(): void
    {
        $table = $this->createTable();
        $booking = $this->createBooking($table, 'completed', now()->toDateString());
        $this->signInAsAdmin();
        foreach (['completed', 'no_show', 'compensated', 'converted_to_delivery'] as $terminalStatus) {
            $booking->booking_status = $terminalStatus;
            $booking->save();
            $response = $this->postJson('/api/booking-tables/availability', [
                'date' => now()->toDateString(), 'start_time' => '12:00:00', 'end_time' => '13:00:00',
            ])->assertOk();
            $this->assertSame([], $response->json('occupied_tables'));

            $suffix = strtoupper(substr(md5($terminalStatus), 0, 10));
            $customer = User::create(['username' => 'rel-' . strtolower($suffix), 'email' => $terminalStatus . '@example.test']);
            $orderId = 'REL-' . $suffix;
            $order = Order::create(['order_id' => $orderId, 'user_id' => $customer->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 0]);
            $replacement = BookingTable::create([
                'booking_id' => 'REL-' . $suffix, 'order_id' => $order->order_id,
                'table_number' => $table->table_number, 'restaurant_table_id' => $table->restaurant_table_id,
                'booking_date' => now()->toDateString(), 'start_time' => '12:00', 'end_time' => '13:00',
                'booking_status' => 'scheduled', 'B_payment_status' => 'paid',
            ]);
            $replacement->booking_status = 'cancelled';
            $replacement->save();
        }
    }
}
