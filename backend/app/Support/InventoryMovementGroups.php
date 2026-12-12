<?php

namespace App\Support;

use App\Models\IngredientStockTransaction;
use App\Models\StockDocumentItem;
use App\Models\StockDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Read-only presentation groups; the immutable ledger remains the source of quantities. */
class InventoryMovementGroups
{
    private const KEY = "CASE WHEN ingredient_stock_transactions.transaction_type = 'consumption' AND ingredient_stock_transactions.order_id IS NOT NULL THEN 'order:' || ingredient_stock_transactions.order_id WHEN history_document.document_id IS NOT NULL THEN 'document:' || history_document.document_id::text ELSE 'transaction:' || ingredient_stock_transactions.ingredient_transaction_id::text END";

    private static function joined(Builder $query): Builder
    {
        return $query->leftJoinSub(DB::table('stock_document_items')->selectRaw('transaction_id, MIN(document_id) AS document_id')->groupBy('transaction_id'), 'history_document', fn ($join) => $join->on('history_document.transaction_id', '=', 'ingredient_stock_transactions.ingredient_transaction_id'));
    }

    public static function paginate(Builder $filtered): array
    {
        $page = self::joined(clone $filtered)->reorder()->selectRaw(self::KEY.' AS group_key, MAX(ingredient_stock_transactions.ingredient_transaction_id) AS last_id')->groupByRaw(self::KEY)->orderByDesc('last_id')->paginate(25);
        $keys = $page->getCollection()->pluck('group_key');
        if ($keys->isEmpty()) return ['data' => [], 'last_page' => $page->lastPage(), 'total' => $page->total()];
        // Fetch complete groups after pagination, even if a group has more than one page of ingredients.
        $entries = self::joined(IngredientStockTransaction::query())->select('ingredient_stock_transactions.*')->selectRaw(self::KEY.' AS group_key')
            ->whereIn(DB::raw(self::KEY), $keys)->with(['stock.ingredient', 'lot', 'order.items.dish'])->orderBy('ingredient_transaction_id')->get();
        $snapshots = StockDocumentItem::with('document')->whereIn('transaction_id', $entries->pluck('ingredient_transaction_id'))->get()->keyBy('transaction_id');
        $originalCodes = StockDocument::whereIn('id', $snapshots->pluck('document.reverses_document_id')->filter()->unique())->pluck('code', 'id');
        $groups = $entries->groupBy('group_key');
        $data = $keys->map(function ($key) use ($groups, $snapshots, $originalCodes) {
            $rows = $groups->get($key);
            $first = $rows->first();
            $document = $snapshots->get($first->ingredient_transaction_id)?->document;
            $lines = $rows->map(function ($entry) use ($snapshots) {
                $snapshot = $snapshots->get($entry->ingredient_transaction_id);
                $ingredient = $entry->stock?->ingredient;
                return [
                    'transaction_id' => $entry->ingredient_transaction_id, 'order_item_id' => $snapshot?->order_item_id,
                    'ingredient_id' => $ingredient?->ingredient_id, 'ingredient_code' => $snapshot?->ingredient_code ?? $ingredient?->ingredient_code,
                    'name_vi' => $snapshot?->name_vi ?: ($ingredient?->ingredient_name_vi ?: $entry->ingredient_name),
                    'name_en' => $snapshot?->name_en ?: ($ingredient?->ingredient_name ?: $entry->ingredient_name),
                    'batch_code' => $snapshot?->batch_code ?? $entry->lot?->batch_code,
                    'unit_code' => $entry->unit_code, 'quantity' => $entry->quantity,
                    'quantity_before' => $entry->quantity_before, 'quantity_after' => $entry->quantity_after,
                    'direction' => StockDecimal::cmp($entry->quantity_after, $entry->quantity_before) >= 0 ? 'increase' : 'decrease',
                    'unit_price' => $entry->cost_per_stock_unit,
                    'amount' => $entry->cost_per_stock_unit === null ? null : StockDecimal::mul($entry->quantity, $entry->cost_per_stock_unit, 2),
                    'reason' => $entry->reason,
                ];
            })->values();
            $dishes = $first->transaction_type === 'consumption' ? ($first->order?->items->map(fn ($item) => [
                'order_item_id' => $item->order_item_id, 'name_vi' => $item->dish?->dish_name,
                'name_en' => $item->dish?->dish_name_en, 'quantity' => $item->quantity,
                'lines' => $lines->where('order_item_id', $item->order_item_id)->values(),
            ])->filter(fn ($item) => $item['lines']->isNotEmpty())->values() ?? collect()) : collect();
            return [
                'group_key' => $key, 'type' => $first->transaction_type, 'document_code' => $document?->code,
                'order_id' => $first->order_id, 'reference_code' => $first->reference_code,
                'original_document_code' => $originalCodes->get($document?->reverses_document_id),
                'created_at_display' => $rows->last()->created_at?->copy()->timezone(config('app.timezone'))->format('d/m/Y H:i:s'),
                'ingredient_count' => $rows->pluck('ingredient_stock_id')->unique()->count(),
                'reason' => $document?->reason ?: $first->reason, 'lines' => $lines, 'dishes' => $dishes,
                'unattributed_lines' => $lines->whereNotIn('order_item_id', $dishes->pluck('order_item_id'))->values(),
            ];
        });
        return ['data' => $data->values(), 'last_page' => $page->lastPage(), 'total' => $page->total()];
    }
}
