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

        DB::table('booking_tables')->insert([
            'booking_id' => 'DASH-BOOK-EXTRA', 'order_id' => 'DASH-VNPAY-PAID', 'table_number' => 903,
            'booking_date' => $now->toDateString(), 'start_time' => '18:00:00', 'end_time' => '19:00:00',
            'B_payment_status' => 'paid', 'booking_status' => 'Completed',
        ]); // Multiple tables still count as one completed order.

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
    public function test_summary_preserves_snapshot_fallback_tiers_and_payment_boundaries(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 14)->setTime(12, 0));
        $user = User::factory()->create();
        $type = DB::table('dish_types')->insertGetId(['type_name' => 'Summary test'], 'type_id');
        $variable = DB::table('ingredients')->insertGetId(['ingredient_name' => 'Variable', 'ingredient_key' => 'summary-variable', 'cost_per_unit' => 9], 'ingredient_id');
        $fixed = DB::table('ingredients')->insertGetId(['ingredient_name' => 'Fixed', 'ingredient_key' => 'summary-fixed', 'cost_per_unit' => 4], 'ingredient_id');
        $dishes = [];
        foreach (['tiered', 'fixed', 'legacy'] as $name) {
            $dishes[$name] = DB::table('dishes')->insertGetId(['type_id' => $type, 'dish_name' => $name, 'price' => 100, 'image_url' => ''], 'dish_id');
        }
        foreach (['tiered' => 'medium', 'fixed' => 'fixed'] as $name => $group) {
            DB::table('dish_price_profiles')->insert(['dish_id' => $dishes[$name], 'price_group' => $group,
                'price_low' => 100, 'price_standard' => 100, 'price_high' => 100, 'fixed_cost_per_serving' => 3]);
        }
        foreach ([['tiered', $variable, true, 2, 3, 5, 1.5], ['fixed', $variable, false, 3, 3, 3, 2], ['legacy', $fixed, false, 2, 2, 2, null]] as [$name, $ingredient, $isVariable, $low, $standard, $high, $cost]) {
            DB::table('dish_recipe_measurements')->insert(['dish_id' => $dishes[$name], 'ingredient_id' => $ingredient,
                'quantity_unit' => 'g', 'quantity_low' => $low, 'quantity_standard' => $standard,
                'quantity_high' => $high, 'is_variable' => $isVariable, 'unit_cost_snapshot' => $cost]);
        }
        $snapshot = [['ingredient_id' => $variable, 'quantity' => 2, 'unit_cost_snapshot' => 1.25],
            ['ingredient_id' => $fixed, 'quantity' => 3, 'unit_cost_snapshot' => null]];
        $sequence = 0;
        $bill = function (string $dish, ?array $recipe, string $tier = 'standard', int $quantity = 1, string $date = '2026-05-20', array $options = []) use (&$sequence, $user, $dishes): string {
            $id = 'SUMMARY-'.++$sequence;
            $timestamp = $date.' 12:00:00';
            DB::table('orders')->insert(['order_id' => $id, 'user_id' => $user->user_id, 'order_type' => 'delivery', 'subtotal_price' => 100, 'created_at' => $timestamp]);
            DB::table('bills')->insert(['bill_id' => $id, 'order_id' => $id, 'user_id' => $user->user_id,
                'total_price' => 100, 'payment_method' => $options['method'] ?? 'vnpay',
                'payment_confirmed_at' => ($options['confirmed'] ?? true) ? $timestamp : null, 'created_at' => $timestamp]);
            DB::table('deliveries')->insert(['delivery_id' => $id, 'order_id' => $id, 'address' => 'Test',
                'D_payment_status' => $options['payment_status'] ?? 'paid', 'delivery_status' => $options['status'] ?? 'completed']);
            DB::table('order_items')->insert(['order_id' => $id, 'dish_id' => $dishes[$dish], 'quantity' => $quantity,
                'price_tier' => $tier, 'unit_price' => 100, 'ingredient_quantities_snapshot' => $recipe === null ? null : json_encode($recipe)]);
            return $id;
        };
        $bill('tiered', $snapshot, quantity: 2); // (2 * 1.25 + 3 fixed) * 2 = 11
        $bill('tiered', null, tier: 'high'); // 5 * 1.5 + 3 = 10.5
        $bill('tiered', []); // Non-null empty snapshot: fixed allowance only = 3
        $bill('tiered', $snapshot, quantity: 3, date: '2026-06-01'); // Same snapshot, different month/quantity = 16.5
        $bill('fixed', $snapshot, quantity: 3); // Direct: (2 * 1.25 + 3 * 4) * 3 = 43.5
        $bill('fixed', null); // Fixed-price fallback: 3 * 2 = 6
        $bill('legacy', $snapshot); // No profile: direct snapshot cost = 14.5
        $bill('legacy', null, tier: 'low'); // Fixed ingredient: standard quantity * catalog cost = 8
        $bill('tiered', $snapshot, options: ['method' => 'cash']); // Counted as an order, not VNPay revenue/profit
        $bill('tiered', $snapshot, options: ['method' => 'ADMIN_TEST_FREE']);
        $bill('tiered', $snapshot, options: ['confirmed' => false]);
        $bill('tiered', $snapshot, options: ['status' => 'shipping']);
        $bill('tiered', $snapshot, options: ['payment_status' => 'refund_pending']);
        $bill('tiered', $snapshot, date: '2025-12-31');
        $bill('tiered', $snapshot, date: '2026-06-15'); // Future bills excluded
        $refunded = $bill('tiered', $snapshot);
        DB::table('refund_requests')->insert(['order_id' => $refunded, 'user_id' => $user->user_id,
            'refund_method' => 'vnpay', 'status' => 'refunded', 'amount' => 100, 'source_payment_method' => 'vnpay',
            'idempotency_key' => $refunded, 'requested_by' => $user->user_id]);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $controller = app(Admin_DashboardController::class);
        $summary = $controller->summary()->getData(true)['data'];
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertEquals(9, $summary['total_orders']);
        $this->assertEquals(800, $summary['total_revenue']);
        $this->assertEquals(0, $summary['booking_revenue']);
        $this->assertEquals(800, $summary['ship_revenue']);
        $this->assertEquals(687, $summary['ytd_gross_profit']);
        $this->assertEquals(603.5 / 5, $summary['completed_month_gross_profit_average']);
        // Cross-check against the unchanged per-order calculation used by detailed charts.
        $metric = new \ReflectionMethod($controller, 'metricQuery');
        $legacyProfit = $metric->invoke($controller, 'gross_profit')->whereBetween('bills.created_at', [now()->startOfYear(), now()])->first();
        $this->assertEquals($legacyProfit->total, $summary['ytd_gross_profit']);
        $previousProfit = $metric->invoke($controller, 'gross_profit')->whereBetween('bills.created_at', [now()->startOfYear(), now()->startOfMonth()->subSecond()])->first();
        $this->assertEquals($previousProfit->total / 5, $summary['completed_month_gross_profit_average']);

        $may = $controller->daily(Request::create('/', 'GET', ['metric' => 'gross_profit', 'year' => 2026, 'month' => 5]))->getData(true)['data'];
        $this->assertCount(31, $may);
        $this->assertEquals(['day' => 20, 'total' => 603.5, 'booking' => 0, 'ship' => 603.5], $may[19]);
        $this->assertEquals(0, $may[0]['total']);
        $monthly = $controller->monthly(Request::create('/', 'GET', ['metric' => 'gross_profit', 'year' => 2026, 'month_start' => 1, 'month_end' => 6]))->getData(true)['data'];
        $this->assertCount(6, $monthly);
        $this->assertEquals(603.5, $monthly[4]['total']);
        $this->assertEquals(178, $monthly[5]['total']); // Month filters keep future dates in that month, as before.
        $top = $controller->topMonths(Request::create('/', 'GET', ['metric' => 'gross_profit', 'year' => 2026]))->getData(true)['data'];
        $this->assertEquals([5, 6], array_column($top, 'month'));
        $this->assertEquals([1, 2], array_column($top, 'rank'));
        $range = Request::create('/', 'GET', ['from_year' => 2026, 'from_month' => 5, 'to_year' => 2026, 'to_month' => 6]);
        $waterfall = $controller->grossProfitWaterfall($range)->getData(true)['data'];
        $this->assertEquals([
            ['year' => 2026, 'month' => 5, 'revenue' => 700, 'ingredient_cost' => 96.5, 'gross_profit' => 603.5],
            ['year' => 2026, 'month' => 6, 'revenue' => 200, 'ingredient_cost' => 22, 'gross_profit' => 178],
        ], $waterfall);
        $ranking = collect($controller->dishRanking($range)->getData(true)['data'])->keyBy('dish_id');
        // The dish table uses per-item price/quantity, while headline profit uses bill totals.
        $this->assertEquals(753.5, $ranking[$dishes['tiered']]['gross_profit']);
        $this->assertEquals(8, $ranking[$dishes['tiered']]['quantity']);
        $this->assertEquals(350.5, $ranking[$dishes['fixed']]['gross_profit']);
        $this->assertEquals(177.5, $ranking[$dishes['legacy']]['gross_profit']);
        foreach (['null', '{}', '0', json_encode($snapshot, JSON_PRETTY_PRINT)] as $encoded) {
            DB::table('order_items')->where('order_id', 'SUMMARY-3')->update(['ingredient_quantities_snapshot' => $encoded]);
            $expected = $metric->invoke($controller, 'gross_profit')->whereBetween('bills.created_at', ['2026-05-01', '2026-05-31 23:59:59'])->first();
            $actual = $controller->daily(Request::create('/', 'GET', ['metric' => 'gross_profit', 'year' => 2026, 'month' => 5]))->getData(true)['data'];
            $this->assertEquals($expected->total, array_sum(array_column($actual, 'total')));
        }
        $tiedMonth = $bill('tiered', $snapshot, date: '2026-04-20');
        DB::table('bills')->where('order_id', $tiedMonth)->update(['total_price' => 183.5]); // Profit = 178, tied with June.
        $lossMonth = $bill('tiered', $snapshot, date: '2026-03-20');
        DB::table('bills')->where('order_id', $lossMonth)->update(['total_price' => 1]); // Profit = -4.5.
        $top = $controller->topMonths(Request::create('/', 'GET', ['metric' => 'gross_profit', 'year' => 2026]))->getData(true)['data'];
        $this->assertEquals([5, 4, 6], array_column($top, 'month'));
        $this->assertEquals([1, 2, 2], array_column($top, 'rank'));
        $march = $controller->daily(Request::create('/', 'GET', ['metric' => 'gross_profit', 'year' => 2026, 'month' => 3]))->getData(true)['data'];
        $this->assertEquals(-4.5, $march[19]['total']);

    }

    public function test_summary_keeps_empty_totals_and_january_average_semantics(): void
    {
        foreach (['2026-01-14', '2026-06-14'] as $date) {
            $this->travelTo(\Carbon\Carbon::parse($date));
            $summary = app(Admin_DashboardController::class)->summary()->getData(true)['data'];
            $this->assertSame(0, $summary['total_orders']);
            $this->assertEquals(0, $summary['total_revenue']);
            $this->assertEquals(0, $summary['ytd_gross_profit']);
            if (now()->month === 1) $this->assertNull($summary['completed_month_gross_profit_average']);
            else $this->assertEquals(0, $summary['completed_month_gross_profit_average']);
        }
    }

    public function test_holiday_revenue_uses_two_queries_and_keeps_overlapping_inclusive_windows(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-06-14 12:00:00'));
        $user = User::factory()->create();
        foreach ([['A', 100, '12:00:00', true], ['B', 200, '13:00:00', true], ['UNPAID', 900, '12:00:00', false]] as [$id, $amount, $time, $confirmed]) {
            $created = '2026-05-20 '.$time;
            DB::table('orders')->insert(['order_id' => $id, 'user_id' => $user->user_id, 'order_type' => 'delivery', 'subtotal_price' => $amount]);
            DB::table('bills')->insert(['bill_id' => $id, 'order_id' => $id, 'user_id' => $user->user_id, 'total_price' => $amount,
                'payment_method' => 'vnpay', 'payment_confirmed_at' => $confirmed ? $created : null, 'created_at' => $created]);
            DB::table('deliveries')->insert(['delivery_id' => $id, 'order_id' => $id, 'address' => 'Test', 'delivery_status' => 'completed', 'D_payment_status' => 'paid']);
        }
        $events = [
            ['name' => 'Inclusive end', 'start_time' => '2026-05-20 00:00:00', 'end_time' => '2026-05-20 12:00:00'],
            ['name' => 'Overlap', 'start_time' => '2026-05-20 12:00:00', 'end_time' => '2026-05-21 00:00:00'],
            ['name' => 'Same window', 'start_time' => '2026-05-20 00:00:00', 'end_time' => '2026-05-20 12:00:00'],
            ['name' => 'Ongoing', 'start_time' => '2026-05-20 00:00:00', 'end_time' => '2026-06-30 00:00:00'],
        ];
        for ($i = 1; $i <= 10; $i++) $events[] = ['name' => 'Empty '.$i, 'start_time' => '2026-04-01 00:00:00', 'end_time' => '2026-04-02 00:00:00'];
        foreach ($events as $event) DB::table('sale_off_events')->insert([...$event, 'sale_off_percentage' => 10]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $rows = app(Admin_DashboardController::class)->holidays(Request::create('/'))->getData(true)['data'];
        $this->assertCount(2, DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertCount(5, $rows);
        $this->assertEquals('Overlap', $rows[0]['name']);
        $this->assertEquals(300, $rows[0]['revenue']);
        $this->assertEquals(150, $rows[0]['daily_revenue']);
        $this->assertEquals(2, $rows[0]['days']);
        $byName = collect($rows)->keyBy('name');
        $this->assertEquals(100, $byName['Inclusive end']['revenue']);
        $this->assertEquals(100, $byName['Same window']['revenue']);
        $this->assertArrayNotHasKey('Ongoing', $byName->all());
    }

}
