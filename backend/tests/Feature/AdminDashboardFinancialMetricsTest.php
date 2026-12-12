<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\Admin_DashboardController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminDashboardFinancialMetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_financial_summary_counts_only_confirmed_vnpay_and_confirmed_order_revenue(): void
    {
        $user = User::factory()->create();
        $now = now();
        DB::table('orders')->insert([
            ['order_id' => 'DASH-VNPAY-PAID', 'user_id' => $user->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 100, 'created_at' => $now, 'updated_at' => $now],
            ['order_id' => 'DASH-VNPAY-TRY', 'user_id' => $user->user_id, 'order_type' => 'booking_table', 'subtotal_price' => 250, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('bills')->insert([
            ['bill_id' => 'DASH-BILL-1', 'order_id' => 'DASH-VNPAY-PAID', 'user_id' => $user->user_id, 'total_price' => 100, 'payment_method' => 'vnpay', 'vnp_txn_ref' => 'attempt-1', 'payment_confirmed_at' => $now, 'created_at' => $now],
            ['bill_id' => 'DASH-BILL-2', 'order_id' => 'DASH-VNPAY-TRY', 'user_id' => $user->user_id, 'total_price' => 250, 'payment_method' => 'vnpay', 'vnp_txn_ref' => 'attempt-2', 'payment_confirmed_at' => null, 'created_at' => $now],
        ]);
        DB::table('booking_tables')->insert([
            ['booking_id' => 'DASH-BOOK-1', 'order_id' => 'DASH-VNPAY-PAID', 'table_number' => 901, 'booking_date' => $now->toDateString(), 'start_time' => '18:00:00', 'end_time' => '19:00:00', 'B_payment_status' => 'paid', 'booking_status' => 'Completed', 'created_at' => $now, 'updated_at' => $now],
            ['booking_id' => 'DASH-BOOK-2', 'order_id' => 'DASH-VNPAY-TRY', 'table_number' => 902, 'booking_date' => $now->toDateString(), 'start_time' => '18:00:00', 'end_time' => '19:00:00', 'B_payment_status' => 'paid', 'booking_status' => 'Completed', 'created_at' => $now, 'updated_at' => $now],
        ]);

        $response = app(Admin_DashboardController::class)->financialSummary(Request::create('/'));
        $data = $response->getData(true)['data'];

        $this->assertEquals(100, $data['vnpay_gross_collected']);
        $this->assertEquals(100, $data['net_order_revenue']);

        $summary = app(Admin_DashboardController::class)->summary()->getData(true)['data'];
        $this->assertEquals(1, $summary['total_orders']);
        $this->assertEquals(100, $summary['total_revenue']);

        $peak = app(Admin_DashboardController::class)->peakHours(Request::create('/', 'GET', [
            'type' => 'booking', 'year' => $now->year, 'month' => $now->month,
        ]))->getData(true)['data'];
        $this->assertEquals(1, $peak[11]['count']); // index 11 represents hour 18 (7am starts at index 0)
    }
}
