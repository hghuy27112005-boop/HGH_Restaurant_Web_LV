<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Ingredient;
use App\Models\IngredientReservation;
use App\Models\IngredientStockTransaction;
use App\Services\InventoryLedgerService;
use App\Support\InventoryHistoryDates;
use App\Support\StockDecimal as D;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockReportController extends Controller
{
    public function reservations(Request $request)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        if ($request->boolean('by_dish')) {
            return response()->json(\App\Support\InventoryIngredientUsage::paginate($request));
        }

        $query = IngredientReservation::with(['allocations.lot'])->orderByDesc('reservation_id');
        InventoryHistoryDates::apply($query, $request, ['created_at', 'released_at', 'consumed_at']);
        $page = $query->paginate(50);
        $ingredients = Ingredient::whereIn('ingredient_id', $page->getCollection()->pluck('ingredient_id'))->get()->keyBy('ingredient_id');
        $page->through(function ($reservation) use ($ingredients) {
            $ingredient = $ingredients->get($reservation->ingredient_id);
            $reservation->setAttribute('ingredient_code', $ingredient?->ingredient_code);
            $reservation->setAttribute('name_vi', $ingredient?->ingredient_name_vi);
            $reservation->setAttribute('name_en', $ingredient?->ingredient_name);
            foreach (['created_at', 'released_at', 'consumed_at'] as $field) {
                $reservation->setAttribute($field.'_display', $reservation->$field?->copy()->timezone(config('app.timezone'))->format('d/m/Y H:i:s'));
            }

            return $reservation;
        });

        return response()->json($page);
    }

    public function index(Request $request)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        [$from, $until, $selectedDays] = \App\Support\InventoryReportPeriod::bounds($request);
        $movements = IngredientStockTransaction::with('stock')->where('transaction_type', '!=', 'inventory_reconciliation')->where('created_at', '<', $until)->orderBy('ingredient_transaction_id')->get()->groupBy('stock.ingredient_id');
        $available = app(InventoryLedgerService::class)->availableStockQuantities(Ingredient::pluck('ingredient_id')->all());
        $rows = Ingredient::with('stocks.lots')->orderBy('ingredient_id')->get()->map(function ($ingredient) use ($movements, $from, $available, $selectedDays) {
            $opening = $receipt = $issue = $consumption = $adjustment = $value = $gap = '0.000';
            $unknown = 0;
            $days = [];
            foreach ($movements->get($ingredient->ingredient_id, collect()) as $entry) {
                $delta = D::sub($entry->quantity_after, $entry->quantity_before);
                $selected = !$selectedDays || isset($selectedDays[$entry->created_at->format('Y-m-d')]);
                if ($entry->created_at->lt($from)) {
                    $opening = D::add($opening, $delta);
                } elseif (!$selected) {
                    $gap = D::add($gap, $delta);
                } elseif ($entry->transaction_type === 'receipt') {
                    $receipt = D::add($receipt, $delta);
                } elseif (in_array($entry->transaction_type, ['issue', 'consumption'])) {
                    $issue = D::add($issue, $entry->quantity);
                    if ($entry->transaction_type === 'consumption') {
                        $consumption = D::add($consumption, $entry->quantity);
                    }
                } else {
                    $adjustment = D::add($adjustment, $delta);
                }
                if ($selected && ! $entry->created_at->lt($from)) {
                    $day = $entry->created_at->format('Y-m-d');
                    $days[$day] ??= ['date' => $day, 'receipt_value' => '0.00', 'issue_value' => '0.00', 'consumption_quantity' => '0.000'];
                    if ($entry->transaction_type === 'consumption') {
                        $days[$day]['consumption_quantity'] = D::add($days[$day]['consumption_quantity'], $entry->quantity);
                    }
                    if ($entry->cost_per_stock_unit !== null) {
                        $field = $entry->transaction_type === 'receipt' ? 'receipt_value' : (in_array($entry->transaction_type, ['issue', 'consumption']) ? 'issue_value' : null);
                        if ($field) {
                            $days[$day][$field] = D::add($days[$day][$field], D::mul($entry->quantity, $entry->cost_per_stock_unit, 2), 2);
                        }
                    }
                }
                if ($entry->transaction_type !== 'inventory_reconciliation') {
                    if ($entry->cost_per_stock_unit === null && D::cmp($delta, 0) !== 0) {
                        $unknown++;
                    } else {
                        $value = D::add($value, D::mul($delta, $entry->cost_per_stock_unit ?? 0, 6), 6);
                    }
                }
            }
            $closing = D::add(D::add(D::sub(D::add($opening, $receipt), $issue), $adjustment), $gap);
            $stock = $ingredient->stocks->first();
            $lotTotal = $stock?->lots->reduce(fn ($n, $l) => D::add($n, $l->quantity_remaining), '0.000') ?? '0.000';
            $currentLedger = IngredientStockTransaction::where('ingredient_stock_id', $stock?->ingredient_stock_id)->where('transaction_type', '!=', 'inventory_reconciliation')->selectRaw('COALESCE(SUM(quantity_after - quantity_before), 0) AS balance')->value('balance') ?? 0;
            $expiring = $stock?->lots->filter(fn ($l) => $l->quantity_remaining > 0 && $l->expiry_date && $l->expiry_date->lte(today()->addDays($ingredient->expiry_warning_days)))->count() ?? 0;

            return ['ingredient_id' => $ingredient->ingredient_id, 'ingredient_code' => $ingredient->ingredient_code, 'name_vi' => $ingredient->ingredient_name_vi, 'name_en' => $ingredient->ingredient_name, 'unit' => $ingredient->quantity_unit,
                'unselected_change' => $gap, 'opening' => $opening, 'receipts' => $receipt, 'issues' => $issue, 'consumption' => $consumption, 'adjustments' => $adjustment, 'closing' => $closing,
                'closing_value' => $unknown ? null : D::value($value, 2), 'unknown_cost_movements' => $unknown,
                'on_hand' => $stock?->quantity_left ?? '0.000', 'available' => $available[$ingredient->ingredient_id] ?? 0,
                'low_stock' => D::cmp($available[$ingredient->ingredient_id] ?? 0, $ingredient->minimum_stock) < 0, 'expiring_lots' => $expiring,
                'reconciled' => D::cmp($lotTotal, $stock?->quantity_left ?? 0) === 0 && D::cmp($currentLedger, $stock?->quantity_left ?? 0) === 0,
                'days' => array_values($days)];
        });
        $dishUsage = [];
        if (!$request->boolean('dish_grouped')) {
            $dishQuery = DB::table('ingredient_reservation_allocations as a')->join('ingredient_stock_reservations as r', 'r.reservation_id', '=', 'a.reservation_id')->join('order_items as oi', 'oi.order_item_id', '=', 'a.order_item_id')->join('dishes as d', 'd.dish_id', '=', 'oi.dish_id')->join('orders as o', 'o.order_id', '=', 'oi.order_id')->where('a.status', 'consumed')->where('a.consumed_at', '>=', $from)->where('a.consumed_at', '<', $until)->selectRaw('r.ingredient_id, d.dish_id, d.dish_name, d.dish_name_en, o.order_type, SUM(a.quantity) AS quantity')->groupBy('r.ingredient_id', 'd.dish_id', 'd.dish_name', 'd.dish_name_en', 'o.order_type');
            InventoryHistoryDates::apply($dishQuery, $request, ['a.consumed_at']);
            $dishUsage = $dishQuery->get();
        }

        return response()->json(['data' => $rows, 'dish_usage' => $dishUsage, 'selected_dates' => array_keys($selectedDays), 'from' => $from->toDateString(), 'to' => $until->subDay()->toDateString()]);
    }
    public function dishes(Request $request)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        return response()->json(\App\Support\InventoryDishReport::summary($request));
    }

    public function dishDetails(Request $request, int $dishId)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        return response()->json(\App\Support\InventoryDishReport::details($request, $dishId));
    }

}
