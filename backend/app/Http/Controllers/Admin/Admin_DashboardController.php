<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class Admin_DashboardController extends Controller
{
    // =========================================================================
    // Helper dùng chung
    // =========================================================================

    /**
     * Query gốc: bill của các đơn ĐÃ HOÀN THÀNH (completed).
     * - metric 'revenue': confirmed VNPay collections, excluding refunded orders.
     * - metric 'orders': đơn đã hoàn tất và có marker xác nhận thanh toán, trừ đơn admin test.
     * Dùng EXISTS thay vì join để đơn nhiều bàn không bị nhân dòng.
     */
    private function completedBillsQuery(string $metric)
    {
        $q = DB::table('bills')
            ->join('orders', 'bills.order_id', '=', 'orders.order_id')
            ->where(function ($w) {
                $w->where(function ($b) {
                    $b->where('orders.order_type', 'booking_table')
                        ->whereExists(function ($s) {
                            $s->select(DB::raw(1))
                                ->from('booking_tables')
                                ->whereColumn('booking_tables.order_id', 'orders.order_id')
                                ->where('booking_tables.booking_status', \App\Models\BookingTable::persistedStatuses(['completed'])[0]);
                        });
                })->orWhere(function ($d) {
                    $d->where('orders.order_type', 'delivery')
                        ->whereExists(function ($s) {
                            $s->select(DB::raw(1))
                                ->from('deliveries')
                                ->whereColumn('deliveries.order_id', 'orders.order_id')
                                ->where('deliveries.delivery_status', 'completed');
                        });
                });
            });

        $q->whereNotExists(function ($refund) {
            $refund->select(DB::raw(1))->from('refund_requests')
                ->whereColumn('refund_requests.order_id', 'bills.order_id')
                ->whereIn('refund_requests.status', ['refunded', 'refund_received']);
        });
        $q->whereNotExists(function ($pending) {
            $pending->select(DB::raw(1))->from('booking_tables')
                ->whereColumn('booking_tables.order_id', 'bills.order_id')
                ->whereIn('booking_tables.B_payment_status', ['refund_pending', 'refunded']);
        })->whereNotExists(function ($pending) {
            $pending->select(DB::raw(1))->from('deliveries')
                ->whereColumn('deliveries.order_id', 'bills.order_id')
                ->whereIn('deliveries.D_payment_status', ['refund_pending', 'refunded']);
        });

        // All dashboard order metrics use the same confirmed-payment boundary.
        // A payment attempt/reference alone is not proof that funds were received.
        $q->whereNotNull('bills.payment_confirmed_at');

        if ($metric === 'revenue') {
            $q->where('bills.payment_method', 'vnpay');
        } else {
            $q->whereNotNull('bills.payment_method')
                ->where('bills.payment_method', '<>', 'ADMIN_TEST_FREE');
        }

        return $q;
    }

    /**
     * Thêm 3 cột tổng hợp: total / booking / ship.
     * revenue -> cộng bills.total_price; orders -> đếm số đơn (cộng 1).
     */
    /** Variable and fixed ingredient cost estimate for each sold order item. */
    private function orderItemIngredientCostsQuery()
    {
        $snapshotCosts = DB::table('order_items as snapshot_items')
            ->leftJoin(DB::raw("LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(snapshot_items.ingredient_quantities_snapshot::jsonb) = 'array' THEN snapshot_items.ingredient_quantities_snapshot::jsonb ELSE '[]'::jsonb END) AS snapshot_lines(value)"), function ($join) {
                $join->on(DB::raw('TRUE'), '=', DB::raw('TRUE'));
            })
            ->leftJoin('ingredients as snapshot_ingredients', DB::raw('snapshot_ingredients.ingredient_id'), '=', DB::raw("NULLIF(snapshot_lines.value->>'ingredient_id', '')::bigint"))
            ->select('snapshot_items.order_item_id')
            ->selectRaw("COALESCE(SUM(CASE WHEN snapshot_lines.value->>'unit_cost_snapshot' IS NOT NULL THEN COALESCE((snapshot_lines.value->>'quantity')::numeric, 0) * COALESCE((snapshot_lines.value->>'unit_cost_snapshot')::numeric, 0) ELSE 0 END), 0) AS variable_cost")
            ->selectRaw("COALESCE(SUM(COALESCE((snapshot_lines.value->>'quantity')::numeric, 0) * COALESCE(NULLIF(snapshot_lines.value->>'unit_cost_snapshot', '')::numeric, snapshot_ingredients.cost_per_unit, 0)), 0) AS direct_cost")
            ->groupBy('snapshot_items.order_item_id');

        $fallbackCosts = DB::table('order_items as fallback_items')
            ->join('dish_recipe_measurements as measurements', 'measurements.dish_id', '=', 'fallback_items.dish_id')
            ->leftJoin('ingredients as fallback_ingredients', 'fallback_ingredients.ingredient_id', '=', 'measurements.ingredient_id')
            ->select('fallback_items.order_item_id')
            ->selectRaw("COALESCE(SUM(CASE WHEN measurements.is_variable THEN (CASE fallback_items.price_tier WHEN 'low' THEN measurements.quantity_low WHEN 'high' THEN measurements.quantity_high ELSE measurements.quantity_standard END) * COALESCE(measurements.unit_cost_snapshot, fallback_ingredients.cost_per_unit, 0) ELSE 0 END), 0) AS variable_cost")
            ->selectRaw("COALESCE(SUM((CASE WHEN measurements.is_variable THEN CASE fallback_items.price_tier WHEN 'low' THEN measurements.quantity_low WHEN 'high' THEN measurements.quantity_high ELSE measurements.quantity_standard END ELSE measurements.quantity_standard END) * COALESCE(measurements.unit_cost_snapshot, fallback_ingredients.cost_per_unit, 0)), 0) AS direct_cost")
            ->groupBy('fallback_items.order_item_id');

        return DB::table('order_items as cost_items')
            ->leftJoinSub($snapshotCosts, 'snapshot_costs', 'snapshot_costs.order_item_id', '=', 'cost_items.order_item_id')
            ->leftJoinSub($fallbackCosts, 'fallback_costs', 'fallback_costs.order_item_id', '=', 'cost_items.order_item_id')
            ->leftJoin('dish_price_profiles as price_profiles', 'price_profiles.dish_id', '=', 'cost_items.dish_id')
            ->select('cost_items.order_item_id', 'cost_items.order_id', 'cost_items.dish_id', 'cost_items.quantity', 'cost_items.price_tier')
            ->selectRaw("(CASE WHEN price_profiles.price_group = 'fixed' OR price_profiles.dish_id IS NULL THEN CASE WHEN cost_items.ingredient_quantities_snapshot IS NOT NULL THEN COALESCE(snapshot_costs.direct_cost, 0) ELSE COALESCE(fallback_costs.direct_cost, 0) END ELSE (CASE WHEN cost_items.ingredient_quantities_snapshot IS NOT NULL THEN COALESCE(snapshot_costs.variable_cost, 0) ELSE COALESCE(fallback_costs.variable_cost, 0) END) + COALESCE(price_profiles.fixed_cost_per_serving, 0) END) * cost_items.quantity AS ingredient_cost");
    }

    private function orderIngredientCostsQuery()
    {
        return DB::query()->fromSub($this->orderItemIngredientCostsQuery(), 'costed_items')
            ->select('costed_items.order_id')
            ->selectRaw('COALESCE(SUM(costed_items.ingredient_cost), 0) AS ingredient_cost')
            ->groupBy('costed_items.order_id');
    }

    private function completedProfitBillsQuery()
    {
        return $this->completedBillsQuery('revenue')
            ->leftJoinSub($this->orderIngredientCostsQuery(), 'dashboard_order_costs', 'dashboard_order_costs.order_id', '=', 'bills.order_id');
    }

    /** Add total / booking / ship values for revenue, gross profit, or completed order count. */
    private function metricQuery(string $metric)
    {
        if ($metric === 'gross_profit') {
            $value = '(bills.total_price - COALESCE(dashboard_order_costs.ingredient_cost, 0))';
            return $this->completedProfitBillsQuery()->select(
                DB::raw("COALESCE(SUM($value), 0) as total"),
                DB::raw("COALESCE(SUM(CASE WHEN orders.order_type = 'booking_table' THEN $value ELSE 0 END), 0) as booking"),
                DB::raw("COALESCE(SUM(CASE WHEN orders.order_type = 'delivery' THEN $value ELSE 0 END), 0) as ship")
            );
        }

        $val = $metric === 'orders' ? '1' : 'bills.total_price';
        $queryMetric = $metric === 'orders' ? 'orders' : 'revenue';
        return $this->completedBillsQuery($queryMetric)->select(
            DB::raw("COALESCE(SUM($val), 0) as total"),
            DB::raw("COALESCE(SUM(CASE WHEN orders.order_type = 'booking_table' THEN $val ELSE 0 END), 0) as booking"),
            DB::raw("COALESCE(SUM(CASE WHEN orders.order_type = 'delivery' THEN $val ELSE 0 END), 0) as ship")
        );
    }

    private function metricFromRequest(Request $request): string
    {
        return match ($request->get('metric')) {
            'orders' => 'orders',
            'gross_profit' => 'gross_profit',
            default => 'revenue',
        };
    }

    private function num($v): float
    {
        return (float) $v;
    }

    /**
     * Hạng thi đấu (1,1,3): giữ các dòng có rank <= $topN, đồng hạng thì giữ hết.
     */
    private function applyCompetitionRank(array $rows, string $field, int $topN): array
    {
        $result = [];
        $rank = 0;
        $prev = null;
        $index = 0;

        foreach ($rows as $row) {
            $index++;
            $value = (float) $row[$field];

            if ($prev === null || $value != $prev) {
                $rank = $index;
                $prev = $value;
            }
            if ($rank > $topN) {
                break;
            }

            $row['rank'] = $rank;
            $result[] = $row;
        }

        return $result;
    }

    // =========================================================================
    // Three headline cards: year-to-date gross profit, completed orders, and
    // average gross profit over fully completed months in the current year.
    // =========================================================================
    public function summary()
    {
        $asOf = now();
        $from = $asOf->copy()->startOfYear();
        $completedMonths = $asOf->month - 1;
        $previousMonthsEnd = $asOf->copy()->startOfMonth()->subSecond();
        $paidBills = $this->completedBillsQuery('orders')->whereBetween('bills.created_at', [$from, $asOf]);
        $revenueValue = "CASE WHEN bills.payment_method = 'vnpay' THEN bills.total_price ELSE 0 END";
        $billTotals = $paidBills
            ->selectRaw('COUNT(*) AS total_orders')
            ->selectRaw("COALESCE(SUM($revenueValue), 0) AS total_revenue")
            ->selectRaw("COALESCE(SUM(CASE WHEN orders.order_type = 'booking_table' THEN $revenueValue ELSE 0 END), 0) AS booking_revenue")
            ->selectRaw("COALESCE(SUM(CASE WHEN orders.order_type = 'delivery' THEN $revenueValue ELSE 0 END), 0) AS ship_revenue")
            ->selectRaw("COALESCE(SUM(CASE WHEN bills.created_at <= ? THEN $revenueValue ELSE 0 END), 0) AS previous_months_revenue", [$previousMonthsEnd]);
        $revenueBills = $this->completedBillsQuery('revenue')->whereBetween('bills.created_at', [$from, $asOf])
            ->select('bills.order_id', 'bills.created_at');
        $ingredientTotals = $this->summaryIngredientTotalsQuery($revenueBills, $previousMonthsEnd);
        $totals = DB::query()->fromSub($billTotals, 'bill_totals')
            ->crossJoinSub($ingredientTotals, 'ingredient_totals')
            ->select('bill_totals.*')
            ->selectRaw('bill_totals.total_revenue - ingredient_totals.total_cost AS total_profit')
            ->selectRaw('bill_totals.previous_months_revenue - ingredient_totals.previous_months_cost AS previous_months_profit')
            ->first();

        return response()->json([
            'data' => [
                'ytd_gross_profit' => $this->num($totals->total_profit),
                'total_orders' => (int) $totals->total_orders,
                'completed_month_gross_profit_average' => $completedMonths > 0
                    ? $this->num($totals->previous_months_profit) / $completedMonths : null,
                // Retain legacy summary fields for any existing non-dashboard consumer.
                'total_revenue' => $this->num($totals->total_revenue),
                'booking_revenue' => $this->num($totals->booking_revenue),
                'ship_revenue' => $this->num($totals->ship_revenue),
            ],
        ]);
    }

    /**
     * Identical sold recipes have the same unit cost. Sum their sold quantities first,
     * then expand each distinct snapshot once instead of once per order item.
     * Keep dish, tier and the entire snapshot in the key so historical prices and
     * custom portions remain distinct. A non-null empty snapshot never uses fallback.
     */
    private function summaryIngredientTotalsQuery(Builder $revenueBills, Carbon $previousMonthsEnd): Builder
    {
        $items = DB::table('order_items as summary_source')
            ->joinSub($revenueBills, 'revenue_bills', 'revenue_bills.order_id', '=', 'summary_source.order_id')
            ->select('summary_source.dish_id', 'summary_source.price_tier')
            ->selectRaw('summary_source.ingredient_quantities_snapshot::text AS recipe_snapshot_text')
            ->selectRaw('SUM(summary_source.quantity) AS sold_quantity')
            ->selectRaw('SUM(CASE WHEN revenue_bills.created_at <= ? THEN summary_source.quantity ELSE 0 END) AS previous_months_quantity', [$previousMonthsEnd])
            ->groupByRaw('summary_source.dish_id, summary_source.price_tier, summary_source.ingredient_quantities_snapshot::text');

        $costed = $this->recipeGroupCostsQuery($items);
        return DB::query()->fromSub($costed, 'costed_groups')
            ->selectRaw('COALESCE(SUM(costed_groups.unit_cost * costed_groups.sold_quantity), 0) AS total_cost')
            ->selectRaw('COALESCE(SUM(costed_groups.unit_cost * costed_groups.previous_months_quantity), 0) AS previous_months_cost');
    }

    /** Cost one distinct dish/tier/snapshot using the same historical/fallback rules everywhere. */
    private function recipeGroupCostsQuery(Builder $items): Builder
    {
        // Group the stored JSON text first; parse only distinct recipes. Different
        // encodings can stay separate groups without changing any cost or totals.
        $items = DB::query()->fromSub($items, 'grouped_recipes')->select('grouped_recipes.*')
            ->selectRaw('grouped_recipes.recipe_snapshot_text::jsonb AS recipe_snapshot');
        $snapshotCosts = DB::query()
            ->fromRaw("jsonb_array_elements(CASE WHEN jsonb_typeof(summary_items.recipe_snapshot) = 'array' THEN summary_items.recipe_snapshot ELSE '[]'::jsonb END) AS snapshot_lines(value)")
            ->leftJoin('ingredients as snapshot_ingredients', 'snapshot_ingredients.ingredient_id', '=', DB::raw("NULLIF(snapshot_lines.value->>'ingredient_id', '')::bigint"))
            ->selectRaw("COALESCE(SUM(CASE WHEN snapshot_lines.value->>'unit_cost_snapshot' IS NOT NULL THEN COALESCE((snapshot_lines.value->>'quantity')::numeric, 0) * COALESCE((snapshot_lines.value->>'unit_cost_snapshot')::numeric, 0) ELSE 0 END), 0) AS variable_cost")
            ->selectRaw("COALESCE(SUM(COALESCE((snapshot_lines.value->>'quantity')::numeric, 0) * COALESCE(NULLIF(snapshot_lines.value->>'unit_cost_snapshot', '')::numeric, snapshot_ingredients.cost_per_unit, 0)), 0) AS direct_cost");
        $fallbackCosts = DB::table('dish_recipe_measurements as measurements')
            ->leftJoin('ingredients as fallback_ingredients', 'fallback_ingredients.ingredient_id', '=', 'measurements.ingredient_id')
            ->whereColumn('measurements.dish_id', 'summary_items.dish_id')
            ->whereRaw('summary_items.recipe_snapshot IS NULL')
            ->selectRaw("COALESCE(SUM(CASE WHEN measurements.is_variable THEN (CASE summary_items.price_tier WHEN 'low' THEN measurements.quantity_low WHEN 'high' THEN measurements.quantity_high ELSE measurements.quantity_standard END) * COALESCE(measurements.unit_cost_snapshot, fallback_ingredients.cost_per_unit, 0) ELSE 0 END), 0) AS variable_cost")
            ->selectRaw("COALESCE(SUM((CASE WHEN measurements.is_variable THEN CASE summary_items.price_tier WHEN 'low' THEN measurements.quantity_low WHEN 'high' THEN measurements.quantity_high ELSE measurements.quantity_standard END ELSE measurements.quantity_standard END) * COALESCE(measurements.unit_cost_snapshot, fallback_ingredients.cost_per_unit, 0)), 0) AS direct_cost");
        $unitCost = "CASE WHEN price_profiles.price_group = 'fixed' OR price_profiles.dish_id IS NULL THEN CASE WHEN summary_items.recipe_snapshot IS NOT NULL THEN snapshot_costs.direct_cost ELSE fallback_costs.direct_cost END ELSE (CASE WHEN summary_items.recipe_snapshot IS NOT NULL THEN snapshot_costs.variable_cost ELSE fallback_costs.variable_cost END) + COALESCE(price_profiles.fixed_cost_per_serving, 0) END";
        return DB::query()->fromSub($items, 'summary_items')
            ->leftJoinLateral($snapshotCosts, 'snapshot_costs')
            ->leftJoinLateral($fallbackCosts, 'fallback_costs')
            ->leftJoin('dish_price_profiles as price_profiles', 'price_profiles.dish_id', '=', 'summary_items.dish_id')
            ->select('summary_items.*')
            ->selectRaw("($unitCost) AS unit_cost");
    }

    /** Aggregate costs by recipe and period before expanding JSON, without joining JSON back to every item. */
    private function profitPeriodsQuery(Carbon $start, Carbon $end, string $granularity): Builder
    {
        // Only internal callers choose these SQL expressions.
        $granularity = $granularity === 'day' ? 'day' : 'month';
        $period = "DATE_TRUNC('$granularity', eligible_bills.created_at)";
        $eligibleBills = $this->completedBillsQuery('revenue')
            ->whereBetween('bills.created_at', [$start, $end])
            ->select('bills.order_id', 'bills.created_at', 'bills.total_price', 'orders.order_type');
        $billTotals = DB::table('eligible_bills')
            ->selectRaw("$period AS period")
            ->selectRaw('SUM(eligible_bills.total_price) AS revenue')
            ->selectRaw("SUM(CASE WHEN order_type = 'booking_table' THEN total_price ELSE 0 END) AS booking_revenue")
            ->selectRaw("SUM(CASE WHEN order_type = 'delivery' THEN total_price ELSE 0 END) AS ship_revenue")
            ->groupByRaw($period);
        $recipes = DB::table('order_items as period_items')
            ->join('eligible_bills', 'eligible_bills.order_id', '=', 'period_items.order_id')
            ->select('period_items.dish_id', 'period_items.price_tier', 'eligible_bills.order_type')
            ->selectRaw("$period AS period, period_items.ingredient_quantities_snapshot::text AS recipe_snapshot_text")
            ->selectRaw('SUM(period_items.quantity) AS sold_quantity')
            ->groupByRaw("$period, period_items.dish_id, period_items.price_tier, eligible_bills.order_type, period_items.ingredient_quantities_snapshot::text");
        $costs = DB::query()->fromSub($this->recipeGroupCostsQuery($recipes), 'recipe_costs')
            ->select('recipe_costs.period')
            ->selectRaw('SUM(unit_cost * sold_quantity) AS ingredient_cost')
            ->selectRaw("SUM(CASE WHEN order_type = 'booking_table' THEN unit_cost * sold_quantity ELSE 0 END) AS booking_cost")
            ->selectRaw("SUM(CASE WHEN order_type = 'delivery' THEN unit_cost * sold_quantity ELSE 0 END) AS ship_cost")
            ->groupBy('recipe_costs.period');
        $periods = DB::query()->fromSub($billTotals, 'period_bills')
            ->leftJoinSub($costs, 'period_costs', 'period_costs.period', '=', 'period_bills.period')
            ->select('period_bills.period', 'period_bills.revenue')
            ->selectRaw('period_bills.period::date AS day, EXTRACT(MONTH FROM period_bills.period)::int AS m, EXTRACT(MONTH FROM period_bills.period)::int AS month, EXTRACT(YEAR FROM period_bills.period)::int AS year')
            ->selectRaw('COALESCE(period_costs.ingredient_cost, 0) AS ingredient_cost')
            ->selectRaw('period_bills.revenue - COALESCE(period_costs.ingredient_cost, 0) AS total')
            ->selectRaw('period_bills.revenue - COALESCE(period_costs.ingredient_cost, 0) AS gross_profit')
            ->selectRaw('period_bills.booking_revenue - COALESCE(period_costs.booking_cost, 0) AS booking')
            ->selectRaw('period_bills.ship_revenue - COALESCE(period_costs.ship_cost, 0) AS ship');
        // Reuse the paid/completed/refund filter once for both revenue and cost.
        return DB::query()->fromRaw(
            '(WITH eligible_bills AS MATERIALIZED (' . $eligibleBills->toSql() . ') ' . $periods->toSql() . ') AS profit_periods',
            array_merge($eligibleBills->getBindings(), $periods->getBindings())
        )->select('profit_periods.*');
    }

    private function dashboardMonthRange(Request $request): ?array
    {
        $fromYear = (int) $request->get('from_year');
        $fromMonth = (int) $request->get('from_month');
        $toYear = (int) $request->get('to_year');
        $toMonth = (int) $request->get('to_month');

        if ($fromYear < 2000 || $toYear < 2000 || $fromMonth < 1 || $fromMonth > 12
            || $toMonth < 1 || $toMonth > 12 || [$fromYear, $fromMonth] > [$toYear, $toMonth]) {
            return null;
        }

        return [
            Carbon::create($fromYear, $fromMonth, 1)->startOfMonth(),
            Carbon::create($toYear, $toMonth, 1)->endOfMonth(),
            $fromYear,
            $fromMonth,
            $toYear,
            $toMonth,
        ];
    }

    public function grossProfitWaterfall(Request $request)
    {
        $range = $this->dashboardMonthRange($request);
        if (!$range) return response()->json(['message' => 'Khoảng tháng không hợp lệ'], 422);
        [$start, $end, $fromYear, $fromMonth, $toYear, $toMonth] = $range;

        $rows = $this->profitPeriodsQuery($start, $end, 'month')
            ->get()
            ->keyBy(fn ($row) => $row->year . '-' . $row->month);

        $data = [];
        $cursor = $start->copy()->startOfMonth();
        $last = $end->copy()->startOfMonth();
        while ($cursor <= $last) {
            $row = $rows[$cursor->year . '-' . $cursor->month] ?? null;
            $data[] = [
                'year' => $cursor->year,
                'month' => $cursor->month,
                'revenue' => $row ? $this->num($row->revenue) : 0,
                'ingredient_cost' => $row ? $this->num($row->ingredient_cost) : 0,
                'gross_profit' => $row ? $this->num($row->gross_profit) : 0,
            ];
            $cursor->addMonth();
        }

        return response()->json(['data' => $data]);
    }

    /** All-time confirmed VNPay collections, completed refunds, and net order revenue. */
    public function financialSummary()
    {
        $vnpayGross = (float) DB::table('bills')->where('payment_method', 'vnpay')
            ->whereNotNull('payment_confirmed_at')->sum('total_price');
        $vnpayRefunded = (float) DB::table('refund_requests')
            ->where('refund_method', 'vnpay')->whereIn('status', ['refunded', 'refund_received'])->sum('amount');
        $netOrderRevenue = (float) DB::table('bills')
            ->where('payment_method', 'vnpay')
            ->whereNotNull('payment_confirmed_at')
            ->whereNotExists(function ($refund) {
                $refund->select(DB::raw(1))->from('refund_requests')
                    ->whereColumn('refund_requests.order_id', 'bills.order_id')
                    ->whereIn('refund_requests.status', ['refunded', 'refund_received']);
            })->whereNotExists(function ($pending) {
                $pending->select(DB::raw(1))->from('booking_tables')
                    ->whereColumn('booking_tables.order_id', 'bills.order_id')
                    ->whereIn('booking_tables.B_payment_status', ['refund_pending', 'refunded']);
            })->whereNotExists(function ($pending) {
                $pending->select(DB::raw(1))->from('deliveries')
                    ->whereColumn('deliveries.order_id', 'bills.order_id')
                    ->whereIn('deliveries.D_payment_status', ['refund_pending', 'refunded']);
            })->sum('total_price');

        return response()->json(['data' => [
            'vnpay_gross_collected' => $vnpayGross,
            'vnpay_refunds_completed' => $vnpayRefunded,
            'net_order_revenue' => $netOrderRevenue,
            'vnpay_refund_api_integrated' => false,
        ]]);
    }

    // =========================================================================
    // Biểu đồ theo NGÀY trong 1 tháng (đủ 28/29/30/31 ngày, ngày trống = 0)
    // GET admin/dashboard/daily?metric=revenue|orders&year=&month=
    // =========================================================================
    public function daily(Request $request)
    {
        $metric = $this->metricFromRequest($request);
        $year = (int) $request->get('year', now()->year);
        $month = (int) $request->get('month', now()->month);

        if ($month < 1 || $month > 12) {
            return response()->json(['message' => 'Tháng không hợp lệ'], 422);
        }

        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $rows = ($metric === 'gross_profit'
            ? $this->profitPeriodsQuery($start, $end, 'day')
            : $this->metricQuery($metric)
                ->addSelect(DB::raw('DATE(bills.created_at) as day'))
                ->whereBetween('bills.created_at', [$start, $end])
                ->groupBy('day'))
            ->get()
            ->keyBy('day');

        $result = [];
        for ($d = 1; $d <= $start->daysInMonth; $d++) {
            $key = $start->copy()->day($d)->toDateString();
            $r = $rows[$key] ?? null;
            $result[] = [
                'day' => $d,
                'total' => $r ? $this->num($r->total) : 0,
                'booking' => $r ? $this->num($r->booking) : 0,
                'ship' => $r ? $this->num($r->ship) : 0,
            ];
        }

        return response()->json(['data' => $result]);
    }

    // =========================================================================
    // Biểu đồ theo KHOẢNG THÁNG A -> B của 1 năm (đủ mọi tháng trong khoảng, trống = 0)
    // GET admin/dashboard/monthly?metric=&year=&month_start=&month_end=
    // =========================================================================
    public function monthly(Request $request)
    {
        $metric = $this->metricFromRequest($request);
        $year = (int) $request->get('year');
        $a = (int) $request->get('month_start');
        $b = (int) $request->get('month_end');

        if ($year < 2000 || $a < 1 || $b > 12 || $a >= $b) {
            return response()->json(['message' => 'Khoảng tháng không hợp lệ (tháng bắt đầu phải nhỏ hơn tháng kết thúc)'], 422);
        }

        $start = Carbon::create($year, $a, 1)->startOfMonth();
        $end = Carbon::create($year, $b, 1)->endOfMonth();

        $rows = ($metric === 'gross_profit'
            ? $this->profitPeriodsQuery($start, $end, 'month')
            : $this->metricQuery($metric)
                ->addSelect(DB::raw('EXTRACT(MONTH FROM bills.created_at)::int as m'))
                ->whereBetween('bills.created_at', [$start, $end])
                ->groupBy('m'))
            ->get()
            ->keyBy('m');

        $result = [];
        for ($m = $a; $m <= $b; $m++) {
            $r = $rows[$m] ?? null;
            $result[] = [
                'month' => $m,
                'total' => $r ? $this->num($r->total) : 0,
                'booking' => $r ? $this->num($r->booking) : 0,
                'ship' => $r ? $this->num($r->ship) : 0,
            ];
        }

        return response()->json(['data' => $result]);
    }

    // =========================================================================
    // Bảng top 3 tháng cao nhất của 1 năm (đồng hạng giữ hết, tháng không có dữ liệu không hiện)
    // GET admin/dashboard/top-months?metric=&year=
    // =========================================================================
    public function topMonths(Request $request)
    {
        $metric = $this->metricFromRequest($request);
        $year = (int) $request->get('year', now()->year);

        $start = Carbon::create($year, 1, 1)->startOfYear();
        $end = $start->copy()->endOfYear();

        $rows = ($metric === 'gross_profit'
            ? $this->profitPeriodsQuery($start, $end, 'month')
            : $this->metricQuery($metric)
                ->addSelect(DB::raw('EXTRACT(MONTH FROM bills.created_at)::int as m'))
                ->whereBetween('bills.created_at', [$start, $end])
                ->groupBy('m'))
            ->orderByDesc('total')
            ->orderBy('m')
            ->get()
            ->filter(fn ($r) => $metric === 'gross_profit' || $this->num($r->total) > 0)
            ->map(fn ($r) => [
                'month' => (int) $r->m,
                'total' => $this->num($r->total),
                'booking' => $this->num($r->booking),
                'ship' => $this->num($r->ship),
            ])
            ->values()
            ->all();

        return response()->json(['data' => $this->applyCompetitionRank($rows, 'total', 3)]);
    }

    // =========================================================================
    // VÙNG MÓN ĂN
    // =========================================================================

    /**
     * Dòng bán hàng theo món: order_items của các đơn completed (không tính admin test).
     * Số phần và doanh thu gồm các đơn hoàn tất, đã xác nhận thanh toán qua VNPay.
     */
    private function dishSalesQuery()
    {
        return $this->completedBillsQuery('revenue')
            ->join('order_items', 'order_items.order_id', '=', 'orders.order_id');
    }

    private function dishRevenueExpr(): string
    {
        return "COALESCE(SUM(CASE WHEN bills.payment_method = 'vnpay' "
            . "THEN order_items.unit_price * order_items.quantity * (1 - COALESCE(bills.sale_off_percentage, 0) / 100.0) "
            . "ELSE 0 END), 0)";
    }

    /**
     * Đọc và kiểm tra tham số chung của 2 biểu đồ xu hướng (tối đa 5 món, tháng A < B).
     * Trả về [year, a, b, dishIds] hoặc null nếu không hợp lệ.
     */
    private function trendParams(Request $request): ?array
    {
        $year = (int) $request->get('year');
        $a = (int) $request->get('month_start');
        $b = (int) $request->get('month_end');
        $dishIds = array_values(array_unique(array_map('intval', array_filter((array) $request->get('dish_ids', [])))));
        $dishIds = array_slice($dishIds, 0, 5);

        if ($year < 2000 || $a < 1 || $b > 12 || $a >= $b || empty($dishIds)) {
            return null;
        }
        return [$year, $a, $b, $dishIds];
    }

    private function dishInfo(array $dishIds): array
    {
        return DB::table('dishes')
            ->whereIn('dish_id', $dishIds)
            ->orderByRaw('array_position(ARRAY[' . implode(',', $dishIds) . ']::bigint[], dish_id::bigint)')
            ->get(['dish_id', 'dish_name'])
            ->map(fn ($d) => ['dish_id' => (int) $d->dish_id, 'name' => $d->dish_name])
            ->all();
    }

    // Xu hướng món ăn theo số phần + doanh thu
    // GET admin/dashboard/dish-trend?year=&month_start=&month_end=&dish_ids[]=
    public function dishTrend(Request $request)
    {
        $p = $this->trendParams($request);
        if (!$p) {
            return response()->json(['message' => 'Tham số không hợp lệ (chọn 1-5 món, tháng bắt đầu phải nhỏ hơn tháng kết thúc)'], 422);
        }
        [$year, $a, $b, $dishIds] = $p;

        $start = Carbon::create($year, $a, 1)->startOfMonth();
        $end = Carbon::create($year, $b, 1)->endOfMonth();

        $rows = $this->dishSalesQuery()
            ->whereIn('order_items.dish_id', $dishIds)
            ->whereBetween('bills.created_at', [$start, $end])
            ->select(
                DB::raw('EXTRACT(MONTH FROM bills.created_at)::int as m'),
                'order_items.dish_id',
                DB::raw('SUM(order_items.quantity) as qty'),
                DB::raw($this->dishRevenueExpr() . ' as revenue')
            )
            ->groupBy('m', 'order_items.dish_id')
            ->get();

        $map = [];
        foreach ($rows as $r) {
            $map[$r->m . '-' . $r->dish_id] = $r;
        }

        $data = [];
        for ($m = $a; $m <= $b; $m++) {
            $entry = ['month' => $m];
            foreach ($dishIds as $id) {
                $r = $map[$m . '-' . $id] ?? null;
                $entry['dish_' . $id . '_qty'] = $r ? (int) $r->qty : 0;
                $entry['dish_' . $id . '_revenue'] = $r ? (float) $r->revenue : 0;
            }
            $data[] = $entry;
        }

        return response()->json(['data' => $data, 'dishes' => $this->dishInfo($dishIds)]);
    }

    // Xu hướng đánh giá: sao trung bình + số lượt đánh giá theo tháng
    // GET admin/dashboard/dish-rating-trend?year=&month_start=&month_end=&dish_ids[]=
    public function dishRatingTrend(Request $request)
    {
        $p = $this->trendParams($request);
        if (!$p) {
            return response()->json(['message' => 'Tham số không hợp lệ (chọn 1-5 món, tháng bắt đầu phải nhỏ hơn tháng kết thúc)'], 422);
        }
        [$year, $a, $b, $dishIds] = $p;

        $start = Carbon::create($year, $a, 1)->startOfMonth();
        $end = Carbon::create($year, $b, 1)->endOfMonth();

        $rows = DB::table('reviews')
            ->whereIn('dish_id', $dishIds)
            ->whereBetween('created_at', [$start, $end])
            ->select(
                DB::raw('EXTRACT(MONTH FROM created_at)::int as m'),
                'dish_id',
                DB::raw('AVG(rating) as avg_rating'),
                DB::raw('COUNT(*) as cnt')
            )
            ->groupBy('m', 'dish_id')
            ->get();

        $map = [];
        foreach ($rows as $r) {
            $map[$r->m . '-' . $r->dish_id] = $r;
        }

        $data = [];
        for ($m = $a; $m <= $b; $m++) {
            $entry = ['month' => $m];
            foreach ($dishIds as $id) {
                $r = $map[$m . '-' . $id] ?? null;
                $entry['dish_' . $id . '_avg'] = $r ? round((float) $r->avg_rating, 2) : 0;
                $entry['dish_' . $id . '_count'] = $r ? (int) $r->cnt : 0;
            }
            $data[] = $entry;
        }

        return response()->json(['data' => $data, 'dishes' => $this->dishInfo($dishIds)]);
    }

    // Full-menu performance table for a month/year range.
    // GET admin/dashboard/dish-ranking?from_year=&from_month=&to_year=&to_month=
    public function dishRanking(Request $request)
    {
        $range = $this->dashboardMonthRange($request);
        if (!$range) return response()->json(['message' => 'Khoảng tháng không hợp lệ'], 422);
        [$start, $end] = $range;

        $recipes = $this->dishSalesQuery()
            ->whereBetween('bills.created_at', [$start, $end])
            ->select('order_items.dish_id', 'order_items.price_tier')
            ->selectRaw('order_items.ingredient_quantities_snapshot::text AS recipe_snapshot_text')
            ->selectRaw('SUM(order_items.quantity) AS sold_quantity')
            ->selectRaw($this->dishRevenueExpr() . ' AS revenue')
            ->groupByRaw('order_items.dish_id, order_items.price_tier, order_items.ingredient_quantities_snapshot::text');
        $sales = DB::query()->fromSub($this->recipeGroupCostsQuery($recipes), 'dish_recipes')
            ->select('dish_recipes.dish_id')
            ->selectRaw('SUM(sold_quantity) AS qty, SUM(revenue) AS revenue')
            ->selectRaw('COALESCE(SUM(unit_cost * sold_quantity), 0) AS ingredient_cost')
            ->groupBy('dish_recipes.dish_id')->get()->keyBy('dish_id');

        $ratings = DB::table('reviews')
            ->whereBetween('created_at', [$start, $end])
            ->select('dish_id', DB::raw('AVG(rating) as avg_rating'), DB::raw('COUNT(*) as cnt'))
            ->groupBy('dish_id')
            ->get()
            ->keyBy('dish_id');

        $data = DB::table('dishes')
            ->orderBy('dish_id')
            ->get(['dish_id', 'dish_name'])
            ->map(function ($d) use ($sales, $ratings) {
                $s = $sales[$d->dish_id] ?? null;
                $r = $ratings[$d->dish_id] ?? null;
                return [
                    'dish_id' => (int) $d->dish_id,
                    'name' => $d->dish_name,
                    'gross_profit' => $s ? (float) $s->revenue - (float) $s->ingredient_cost : 0,
                    'quantity' => $s ? (int) $s->qty : 0,
                    'avg_rating' => $r ? round((float) $r->avg_rating, 2) : 0,
                    'rating_count' => $r ? (int) $r->cnt : 0,
                ];
            })
            ->values();

        return response()->json(['data' => $data]);
    }

    // =========================================================================
    // KHUNG GIỜ CAO ĐIỂM (7h-22h), đếm theo đơn, chỉ đơn completed, trừ admin test
    // GET admin/dashboard/peak-hours?type=booking|delivery&year=&month=&mode=month|weekday_weekend
    // =========================================================================
    public function peakHours(Request $request)
    {
        $type = $request->get('type') === 'delivery' ? 'delivery' : 'booking';
        $mode = $request->get('mode') === 'weekday_weekend' ? 'weekday_weekend' : 'month';
        $year = (int) $request->get('year', now()->year);
        $month = (int) $request->get('month', now()->month);

        if ($month < 1 || $month > 12) {
            return response()->json(['message' => 'Tháng không hợp lệ'], 422);
        }

        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $hasValidBill = function ($table) {
            return function ($s) use ($table) {
                $s->select(DB::raw(1))
                    ->from('bills')
                    ->whereColumn('bills.order_id', $table . '.order_id')
                    ->whereNotNull('bills.payment_confirmed_at')
                    ->whereNotNull('bills.payment_method')
                    ->where('bills.payment_method', '<>', 'ADMIN_TEST_FREE')
                    ->whereNotExists(function ($refund) {
                        $refund->select(DB::raw(1))->from('refund_requests')
                            ->whereColumn('refund_requests.order_id', 'bills.order_id')
                            ->whereIn('refund_requests.status', ['refunded', 'refund_received']);
                    })
                    ->whereNotExists(function ($pending) use ($table) {
                        $pending->select(DB::raw(1))->from('booking_tables as booking_payment_rows')
                            ->whereColumn('booking_payment_rows.order_id', $table . '.order_id')
                            ->whereIn('booking_payment_rows.B_payment_status', ['refund_pending', 'refunded']);
                    })
                    ->whereNotExists(function ($pending) use ($table) {
                        $pending->select(DB::raw(1))->from('deliveries as delivery_payment_rows')
                            ->whereColumn('delivery_payment_rows.order_id', $table . '.order_id')
                            ->whereIn('delivery_payment_rows.D_payment_status', ['refund_pending', 'refunded']);
                    });
            };
        };

        if ($type === 'booking') {
            // Đơn nhiều bàn có nhiều dòng cùng order_id -> gom theo order_id để đếm 1 lần
            $rows = DB::table('booking_tables')
                ->whereBetween('booking_date', [$start->toDateString(), $end->toDateString()])
                ->where('booking_status', \App\Models\BookingTable::persistedStatuses(['completed'])[0])
                ->whereExists($hasValidBill('booking_tables'))
                ->groupBy('order_id')
                ->select(
                    DB::raw('EXTRACT(HOUR FROM MIN(start_time))::int as hour'),
                    DB::raw('EXTRACT(ISODOW FROM MIN(booking_date))::int as dow')
                )
                ->get();
        } else {
            $rows = DB::table('deliveries')
                ->whereBetween('created_at', [$start, $end])
                ->where('delivery_status', 'completed')
                ->whereExists($hasValidBill('deliveries'))
                ->select(
                    DB::raw('EXTRACT(HOUR FROM created_at)::int as hour'),
                    DB::raw('EXTRACT(ISODOW FROM created_at)::int as dow')
                )
                ->get();
        }

        $hours = range(7, 22);
        $toList = fn (array $counts) => array_map(fn ($h) => ['hour' => $h, 'count' => $counts[$h]], $hours);

        if ($mode === 'weekday_weekend') {
            $weekday = array_fill_keys($hours, 0);
            $weekend = array_fill_keys($hours, 0);
            foreach ($rows as $row) {
                if ($row->hour < 7 || $row->hour > 22) {
                    continue;
                }
                if ($row->dow <= 5) {
                    $weekday[$row->hour]++;
                } else {
                    $weekend[$row->hour]++;
                }
            }
            return response()->json(['data' => ['weekday' => $toList($weekday), 'weekend' => $toList($weekend)]]);
        }

        $counts = array_fill_keys($hours, 0);
        foreach ($rows as $row) {
            if ($row->hour >= 7 && $row->hour <= 22) {
                $counts[$row->hour]++;
            }
        }
        return response()->json(['data' => $toList($counts)]);
    }

    // =========================================================================
    // TOP 10 CUSTOMERS BY MONTH: booking, delivery, and total completed spend.
    // GET admin/dashboard/top-users?year=&month=
    // =========================================================================
    public function topUsers(Request $request)
    {
        $year = (int) $request->get('year', now()->year);
        $month = (int) $request->get('month', now()->month);

        if ($month < 1 || $month > 12) {
            return response()->json(['message' => 'Tháng không hợp lệ'], 422);
        }

        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $rows = $this->completedBillsQuery('revenue')
            ->join('users', 'orders.user_id', '=', 'users.user_id')
            ->whereBetween('bills.created_at', [$start, $end])
            ->groupBy('users.user_id', 'users.username', 'users.email', 'users.tele_number')
            ->havingRaw('SUM(bills.total_price) > 0')
            ->orderByDesc(DB::raw('SUM(bills.total_price)'))
            ->orderBy('users.user_id')
            ->limit(10)
            ->get([
                'users.user_id',
                'users.username',
                'users.tele_number',
                DB::raw("COALESCE(SUM(CASE WHEN orders.order_type = 'booking_table' THEN bills.total_price ELSE 0 END), 0) as booking_spent"),
                DB::raw("COALESCE(SUM(CASE WHEN orders.order_type = 'delivery' THEN bills.total_price ELSE 0 END), 0) as delivery_spent"),
                DB::raw('COALESCE(SUM(bills.total_price), 0) as total_spent'),
            ])
            ->map(fn ($r) => [
                'user_id' => (int) $r->user_id,
                'username' => $r->username,
                'phone' => $r->tele_number,
                'booking_spent' => (float) $r->booking_spent,
                'delivery_spent' => (float) $r->delivery_spent,
                'total_spent' => (float) $r->total_spent,
            ])
            ->values();

        return response()->json(['data' => $rows]);
    }

    // =========================================================================
    // Past events in the current calendar year; revenue is shown as a total and daily average.
    // GET admin/dashboard/holidays
    // =========================================================================
    public function holidays(Request $request)
    {
        $year = now()->year;

        $events = DB::table('sale_off_events')
            ->whereYear('start_time', $year)
            ->where('end_time', '<', now())
            ->orderBy('start_time')
            ->get(['sale_off_id', 'name', 'start_time', 'end_time']);

        $eventRevenue = collect();
        if ($events->isNotEmpty()) {
            $bills = $this->completedBillsQuery('revenue')->select('bills.created_at', 'bills.total_price')
                ->whereBetween('bills.created_at', [$events->min('start_time'), $events->max('end_time')]);
            $eventRevenue = DB::table('sale_off_events as dashboard_events')
                ->whereIn('dashboard_events.sale_off_id', $events->pluck('sale_off_id'))
                ->leftJoinSub($bills, 'event_bills', function ($join) {
                    $join->on('event_bills.created_at', '>=', 'dashboard_events.start_time')
                        ->on('event_bills.created_at', '<=', 'dashboard_events.end_time');
                })
                ->select('dashboard_events.sale_off_id')
                ->selectRaw('COALESCE(SUM(event_bills.total_price), 0) AS revenue')
                ->groupBy('dashboard_events.sale_off_id')->get()->keyBy('sale_off_id');
        }
        $rows = [];
        foreach ($events as $e) {
            $r = $eventRevenue->get($e->sale_off_id);

            $startDay = Carbon::parse($e->start_time)->startOfDay();
            $endDay = Carbon::parse($e->end_time)->startOfDay();
            $days = max(1, (int) $startDay->diffInDays($endDay) + 1);
            $revenue = (float) $r->revenue;

            $rows[] = [
                'name' => $e->name,
                'start_date' => substr((string) $e->start_time, 0, 10),
                'end_date' => substr((string) $e->end_time, 0, 10),
                'days' => $days,
                'daily_revenue' => $revenue / $days,
                'revenue' => $revenue,
            ];
        }
        usort($rows, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
        $rows = array_slice($rows, 0, 5);

        return response()->json(['data' => $rows]);
    }
}
