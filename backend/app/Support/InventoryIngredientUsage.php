<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InventoryIngredientUsage
{
    public static function paginate(Request $request): array
    {
        $data = InventoryValidation::validate($request, ['usage_type' => 'nullable|in:consumed,held,released']);
        $type = $data['usage_type'] ?? 'consumed';
        $timestamp = match ($type) {
            'held' => 'COALESCE(a.created_at, r.created_at)',
            'released' => 'COALESCE(a.released_at, r.released_at)',
            default => 'COALESCE(a.consumed_at, r.consumed_at)',
        };
        $base = DB::table('ingredient_stock_reservations as r')
            ->leftJoin('ingredient_reservation_allocations as a', 'a.reservation_id', '=', 'r.reservation_id');
        if ($type !== 'held') $base->whereNotNull(DB::raw($timestamp));
        $filtered = clone $base;
        InventoryHistoryDates::apply($filtered, $request, [DB::raw($timestamp)]);
        $page = $filtered->selectRaw("r.order_id, a.order_item_id, MAX($timestamp) AS event_at, MAX(r.reservation_id) AS last_id")
            ->groupBy('r.order_id', 'a.order_item_id')->orderByDesc('event_at')->orderByDesc('last_id')->orderByDesc('a.order_item_id')->paginate(25);
        if ($page->isEmpty()) return ['data' => [], 'total' => $page->total(), 'last_page' => $page->lastPage()];
        $keys = $page->getCollection()->map(fn ($row) => $row->order_id.':'.($row->order_item_id ?? 0));
        $orders = $page->getCollection()->pluck('order_id')->unique();
        $rows = $base->whereIn('r.order_id', $orders)
            ->leftJoin('order_items as oi', 'oi.order_item_id', '=', 'a.order_item_id')
            ->leftJoin('dishes as d', 'd.dish_id', '=', 'oi.dish_id')
            ->join('ingredients as i', 'i.ingredient_id', '=', 'r.ingredient_id')
            ->leftJoin('ingredient_stock_lots as l', 'l.inventory_lot_id', '=', 'a.inventory_lot_id')
            ->selectRaw("r.order_id, r.ingredient_id, r.unit_code, r.release_reason, a.order_item_id, a.allocation_id, a.inventory_lot_id, l.batch_code, COALESCE(a.quantity, r.quantity) AS quantity, a.held_available_before, a.held_available_after, a.released_available_before, a.released_available_after, oi.quantity AS servings, d.dish_name AS name_vi, d.dish_name_en AS name_en, i.ingredient_name_vi, i.ingredient_name AS ingredient_name_en, $timestamp AS event_at")
            ->orderBy('a.allocation_id')->get()->groupBy(fn ($row) => $row->order_id.':'.($row->order_item_id ?? 0));
        $movements = collect();
        if ($type === 'consumed') {
            $movements = DB::table('ingredient_stock_transactions as t')
                ->join('ingredient_stocks as s', 's.ingredient_stock_id', '=', 't.ingredient_stock_id')
                ->leftJoin('stock_document_items as di', 'di.transaction_id', '=', 't.ingredient_transaction_id')
                ->whereIn('t.order_id', $orders)->where('t.transaction_type', 'consumption')
                ->select('t.*', 's.ingredient_id', 'di.order_item_id')->orderBy('t.ingredient_transaction_id')->get()
                ->groupBy(fn ($row) => $row->order_id.':'.($row->order_item_id ?? 0).':'.$row->ingredient_id.':'.($row->inventory_lot_id ?? 0));
        }
        $groups = $page->getCollection()->map(function ($header) use ($rows, $movements, $type) {
            $key = $header->order_id.':'.($header->order_item_id ?? 0);
            $entries = $rows->get($key);
            $first = $entries->first();
            $ingredients = $entries->groupBy('ingredient_id')->map(function ($lines) use ($movements, $type) {
                $first = $lines->first();
                $before = $after = null;
                $quantity = StockDecimal::sum($lines, 'quantity');
                if ($type === 'consumed') {
                    $transactions = $lines->flatMap(fn ($line) => $movements->get($line->order_id.':'.($line->order_item_id ?? 0).':'.$line->ingredient_id.':'.($line->inventory_lot_id ?? 0), collect()))->unique('ingredient_transaction_id')->sortBy('ingredient_transaction_id');
                    if ($transactions->isNotEmpty()) {
                        $before = $transactions->first()->quantity_before;
                        $after = $transactions->last()->quantity_after;
                        $quantity = StockDecimal::sum($transactions, 'quantity');
                    }
                } else {
                    $prefix = $type === 'held' ? 'held_available_' : 'released_available_';
                    if ($lines->every(fn ($line) => $line->{$prefix.'before'} !== null && $line->{$prefix.'after'} !== null)) {
                        $before = $first->{$prefix.'before'};
                        $after = $lines->last()->{$prefix.'after'};
                    }
                }
                return ['ingredient_id' => $first->ingredient_id, 'name_vi' => $first->ingredient_name_vi, 'name_en' => $first->ingredient_name_en,
                    'unit' => $first->unit_code, 'quantity' => $quantity, 'before' => $before, 'after' => $after,
                    'lots' => $lines->map(fn ($line) => ['code' => $line->batch_code, 'quantity' => $line->quantity])->values()];
            })->values();
            return ['key' => $type.':'.$key, 'type' => $type, 'order_id' => $first->order_id, 'order_item_id' => $first->order_item_id,
                'name_vi' => $first->name_vi, 'name_en' => $first->name_en, 'servings' => $first->servings,
                'event_at_display' => $header->event_at ? \Carbon\Carbon::parse($header->event_at, config('app.timezone'))->format('d/m/Y H:i:s') : null,
                'reason' => $first->release_reason, 'ingredients' => $ingredients];
        });
        return ['data' => $groups, 'total' => $page->total(), 'last_page' => $page->lastPage()];
    }
}
