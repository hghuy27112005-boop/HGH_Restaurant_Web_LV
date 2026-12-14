<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Ingredient;
use App\Models\IngredientReservation;
use App\Models\IngredientStock;
use App\Models\IngredientStockTransaction;
use App\Models\User;
use App\Services\InventoryLedgerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class Admin_StockController extends Controller
{
    public function ingredientDetails(Request $request, int $id)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        Ingredient::findOrFail($id);
        $base = IngredientStockTransaction::with('lot')->whereHas('stock', fn ($query) => $query->where('ingredient_id', $id));
        $sections = [];
        foreach (['receipts' => '>', 'issues' => '<'] as $key => $operator) {
            $page = (clone $base)->whereColumn('quantity_after', $operator, 'quantity_before')->orderByDesc('ingredient_transaction_id')->paginate(25, ['*'], $key.'_page');
            $snapshots = \App\Models\StockDocumentItem::with('document')->whereIn('transaction_id', $page->getCollection()->modelKeys())->get()->keyBy('transaction_id');
            $page->through(function ($entry) use ($snapshots) {
                $snapshot = $snapshots->get($entry->ingredient_transaction_id);
                $quantity = \App\Support\StockDecimal::abs(\App\Support\StockDecimal::sub($entry->quantity_after, $entry->quantity_before));
                $unit = $entry->unit_code;
                $price = $entry->cost_per_stock_unit;
                $amount = $price === null ? null : \App\Support\StockDecimal::mul($quantity, $price, 2);
                if ($snapshot) {
                    $quantity = $snapshot->actual_quantity;
                    $unit = $snapshot->unit;
                    $price = $snapshot->unit_price;
                    $amount = $snapshot->amount;
                } elseif ($entry->transaction_type === 'receipt' && $entry->lot?->purchase_quantity !== null) {
                    $quantity = $entry->lot->purchase_quantity;
                    $unit = $entry->lot->purchase_unit;
                    $amount = $entry->lot->purchase_cost;
                    $price = $amount === null || \App\Support\StockDecimal::cmp($quantity, 0) === 0 ? null : \App\Support\StockDecimal::div($amount, $quantity);
                }
                return ['transaction_id' => $entry->ingredient_transaction_id, 'date' => $entry->created_at?->toIso8601String(), 'document_code' => $snapshot?->document?->code ?? $entry->reference_code, 'batch_code' => $entry->lot?->batch_code, 'type' => $entry->transaction_type, 'unit' => $unit, 'unit_price' => $price, 'quantity' => $quantity, 'amount' => $amount];
            });
            $sections[$key] = $page;
        }
        return response()->json($sections);
    }
    public function dishIngredientStock(Request $request, int $id)
    {
        $dish = \App\Models\Dish::findOrFail($id);
        $ingredients = app(\App\Services\InventoryDishIngredients::class)->forDish($dish);
        $response = $this->ingredientsByDate($request, $ingredients['ids']);
        return $response->setData([...$response->getData(true), 'missing_ingredients' => $ingredients['missing_ingredients']]);
    }

    public function ingredientsByDate(Request $request, ?array $ingredientIds = null)
    {
        $rows = Ingredient::query()->when($ingredientIds !== null, fn ($query) => $query->whereIn('ingredient_id', $ingredientIds))->orderBy('ingredient_name_vi')->get()->map(function (Ingredient $ingredient) {
            $stock = IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->where('unit_code', $ingredient->quantity_unit)->first();
            $reserved = (float) IngredientReservation::where('ingredient_id', $ingredient->ingredient_id)->where('status', 'active')->sum('quantity');
            $available = app(InventoryLedgerService::class)->availableStockQuantity((int) $ingredient->ingredient_id);
            return [
                'ingredient_id' => $ingredient->ingredient_id,
                'ingredient_key' => $ingredient->ingredient_key,
                'ingredient_code' => $ingredient->ingredient_code,
                'settings_locked' => $ingredient->stocks()->exists() || $ingredient->dishRules()->exists(),
                'ingredient_group' => $ingredient->ingredient_group,
                'aliases' => $ingredient->aliases,
                'is_discontinued' => $ingredient->is_discontinued,
                'minimum_stock' => $ingredient->minimum_stock,
                'expiry_warning_days' => $ingredient->expiry_warning_days,
                'stock_kind' => $ingredient->stock_kind,
                'preparation_basis' => $ingredient->preparation_basis,
                'yield_percent' => $ingredient->yield_percent,
                'ingredient_name' => $ingredient->ingredient_name,
                'ingredient_name_en' => $ingredient->ingredient_name,
                'ingredient_name_vi' => $ingredient->ingredient_name_vi,
                'created_at' => $ingredient->created_at,
                'approval_status' => $ingredient->approval_status,
                'stock_kind' => $ingredient->stock_kind,
                'unit_code' => $ingredient->quantity_unit,
                'on_hand' => (float) ($stock?->quantity_left ?? 0),
                'reserved' => $reserved,
                'available' => $available,
                'purchase_unit' => $ingredient->purchase_unit,
                'purchase_to_stock_factor' => $ingredient->purchase_to_stock_factor,
                'cost_per_unit' => $ingredient->cost_per_unit,
                'ingredient_price' => $ingredient->cost_per_unit === null ? null : \App\Support\StockDecimal::mul($ingredient->cost_per_unit,$ingredient->purchase_to_stock_factor ?? 1,4),
                'ingredient_stock_id' => $stock?->ingredient_stock_id,
                'lots' => $stock?->lots()->orderBy('expiry_date')->orderBy('received_at')->get()->map(fn ($lot) => [
                    'inventory_lot_id' => $lot->inventory_lot_id,
                    'lot_type' => $lot->lot_type,
                    'batch_code' => $lot->batch_code,
                    'received_at' => $lot->received_at,
                    'expiry_date' => $lot->expiry_date?->toDateString(),
                    'quantity_received' => (float) $lot->quantity_received,
                    'quantity_remaining' => (float) $lot->quantity_remaining,
                    'purchase_quantity' => $lot->purchase_quantity === null ? null : (float) $lot->purchase_quantity,
                    'purchase_unit' => $lot->purchase_unit,
                    'purchase_to_stock_factor' => $lot->purchase_to_stock_factor === null ? null : (float) $lot->purchase_to_stock_factor,
                    'purchase_cost' => $lot->purchase_cost === null ? null : (float) $lot->purchase_cost,
                    'cost_per_stock_unit' => $lot->cost_per_stock_unit === null ? null : (float) $lot->cost_per_stock_unit,
                ]) ?? [],
                'quantity_left' => (float) ($stock?->quantity_left ?? 0),
                'quantity_start' => (float) ($stock?->quantity_left ?? 0),
                'refill_count' => 0,
                'balances' => [[
                    'ingredient_stock_id' => $stock?->ingredient_stock_id,
                    'unit_code' => $ingredient->quantity_unit,
                    'quantity_left' => (float) ($stock?->quantity_left ?? 0),
                    'quantity_start' => (float) ($stock?->quantity_left ?? 0),
                    'reserved' => $reserved,
                    'available' => $available,
                ]],
                'lots_reconciled' => !$stock || abs((float) $stock->quantity_left - (float) $stock->lots()->sum('quantity_remaining')) < 0.0005,
            ];
        });
        return response()->json(['data' => $rows, 'date' => now()->toDateString(), 'pagination' => ['total' => $rows->count(), 'per_page' => $rows->count(), 'current_page' => 1, 'last_page' => 1]]);
    }

    public function ingredientHistory(Request $request)
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from', 'search' => 'nullable|string|max:255']);
        $query = IngredientStockTransaction::with(['stock.ingredient', 'order.user', 'lot'])
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($q) => $q->where('reference_code', 'ilike', '%'.$request->input('search').'%')->orWhere('ingredient_name', 'ilike', '%'.$request->input('search').'%')->orWhere('order_id', 'ilike', '%'.$request->input('search').'%')))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', \Carbon\Carbon::parse($request->input('from'))->startOfDay()))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<', \Carbon\Carbon::parse($request->input('to'))->startOfDay()->addDay()))
            ->orderByDesc('ingredient_transaction_id');
        \App\Support\InventoryHistoryDates::apply($query, $request, ['created_at']);
        if ($request->boolean('grouped')) {
            return response()->json(\App\Support\InventoryMovementGroups::paginate($query));
        }
        $history = $query->paginate(50)->through(fn ($transaction) => [
                'transaction_id' => $transaction->ingredient_transaction_id,
                'order_id' => $transaction->order_id,
                'type' => $transaction->transaction_type,
                'ingredient_name' => $transaction->ingredient_name,
                'ingredient_name_en' => $transaction->stock?->ingredient?->ingredient_name,
                'ingredient_name_vi' => $transaction->stock?->ingredient?->ingredient_name_vi,
                'quantity_before' => (float) $transaction->quantity_before,
                'quantity_deducted' => (float) $transaction->quantity_deducted,
                'quantity' => (float) $transaction->quantity,
                'quantity_after' => (float) $transaction->quantity_after,
                'cost_per_stock_unit' => $transaction->cost_per_stock_unit === null ? null : (float) $transaction->cost_per_stock_unit,
                'extended_cost' => $transaction->cost_per_stock_unit === null ? null : \App\Support\StockDecimal::mul($transaction->quantity, $transaction->cost_per_stock_unit, 2),
                'unit_code' => $transaction->unit_code,
                'reason' => $transaction->reason,
                'reference_code' => $transaction->reference_code,
                'actor' => $transaction->actor_user_id,
                'inventory_lot_id' => $transaction->inventory_lot_id,
                'batch_code' => $transaction->lot?->batch_code,
                'expiry_date' => $transaction->lot?->expiry_date?->toDateString(),
                'created_at' => $transaction->created_at,
                'created_at_display' => $transaction->created_at?->copy()->timezone(config('app.timezone'))->format('d/m/Y H:i:s'),
            ]);
        return response()->json(['data' => $history->items(), 'date' => null, 'last_page' => $history->lastPage()]);
    }

    public function receive(Request $request, InventoryLedgerService $ledger)
    {
        $data = $request->validate(['ingredient_id' => 'required|integer|exists:ingredients,ingredient_id', 'purchase_quantity' => 'required|numeric|gt:0', 'purchase_unit' => 'required|string|max:32', 'purchase_cost' => 'required|numeric|min:0', 'reference_code' => 'nullable|string|max:100', 'batch_code' => 'nullable|string|max:100', 'expiry_date' => 'required|date|after_or_equal:today']);
        $transaction = $ledger->receivePurchase((int) $data['ingredient_id'], $data['purchase_quantity'], $data['purchase_unit'], $data['purchase_cost'], $request->user()->user_id, $data['reference_code'] ?? null, $data['batch_code'] ?? null, $data['expiry_date'] ?? null);
        return response()->json(['data' => $transaction], 201);
    }

    public function issue(Request $request, InventoryLedgerService $ledger)
    {
        $data = $request->validate(['ingredient_id' => 'required|integer|exists:ingredients,ingredient_id', 'quantity' => 'required|numeric|gt:0', 'unit' => 'required|in:g,ml', 'reason' => 'required|in:waste_damage,waste_expired,internal_use,supplier_return', 'reference_code' => 'nullable|string|max:100']);
        return response()->json(['data' => $ledger->issue((int) $data['ingredient_id'], $data['quantity'], $data['unit'], $data['reason'], $request->user()->user_id, $data['reference_code'] ?? null)], 201);
    }

    public function adjust(Request $request, InventoryLedgerService $ledger)
    {
        $data = \App\Support\InventoryValidation::validate($request, ['ingredient_id' => 'required|integer|exists:ingredients,ingredient_id', 'counted_quantity' => 'required|numeric|min:0', 'surplus_cost_per_stock_unit' => 'nullable|numeric|decimal:0,6|min:0|max:999999999', 'unit' => 'required|in:g,ml', 'reason' => 'required|string|max:500', 'reference_code' => 'nullable|string|max:100']);
        $transaction = $ledger->adjustToCount((int) $data['ingredient_id'], $data['counted_quantity'], $data['unit'], $data['reason'], $request->user()->user_id, $data['reference_code'] ?? null, $data['surplus_cost_per_stock_unit'] ?? null);
        return response()->json(['data' => $transaction, 'unchanged' => $transaction === null], $transaction ? 201 : 200);
    }

    public function approveIngredient(Request $request, int $ingredientId)
    {
        $data = $request->validate([
            'ingredient_name' => 'required|string|max:255', 'ingredient_name_vi' => 'required|string|max:255',
            'stock_kind' => 'required|in:solid,liquid', 'quantity_unit' => 'required|in:g,ml',
            'purchase_unit' => 'required|string|max:32', 'purchase_to_stock_factor' => 'required|numeric|gt:0',
            'preparation_basis' => 'required|in:input_weight,edible_weight', 'yield_percent' => 'nullable|numeric|gt:0|lte:100',
        ]);
        if (($data['stock_kind'] === 'solid' && $data['quantity_unit'] !== 'g') || ($data['stock_kind'] === 'liquid' && $data['quantity_unit'] !== 'ml')) {
            return response()->json(['message' => 'Solid ingredients use g and liquid ingredients use ml.'], 422);
        }
        if (($data['preparation_basis'] === 'edible_weight') && !isset($data['yield_percent'])) {
            return response()->json(['message' => 'Edible-weight recipes require an explicitly declared yield percentage.'], 422);
        }
        $ingredient = DB::transaction(function () use ($ingredientId, $data) {
            $ingredient = Ingredient::whereKey($ingredientId)->lockForUpdate()->firstOrFail();
            if ($ingredient->approval_status === 'approved') {
                foreach (['stock_kind', 'quantity_unit', 'preparation_basis', 'yield_percent'] as $field) {
                    if (array_key_exists($field, $data) && (string) $data[$field] !== (string) $ingredient->$field) throw \Illuminate\Validation\ValidationException::withMessages([$field => 'Use the catalog editor. / Dùng màn hình sửa danh mục.']);
                }
            }
            $ingredient->fill($data);
            $ingredient->approval_status = 'approved';
            $ingredient->save();
            return $ingredient;
        });
        return response()->json(['data' => $ingredient]);
    }

    public function updateStaffPermissions(Request $request, int $userId)
    {
        abort_unless($request->user()->role === 'admin', 403);
        $data = $request->validate(['permissions' => 'required|array', 'permissions.*' => 'required|in:view,receive,issue,count,approve_ingredients']);
        $staff = User::whereKey($userId)->where('role', 'staff')->firstOrFail();
        $staff->stock_permissions = array_values(array_unique($data['permissions']));
        $staff->save();
        return response()->json(['data' => ['user_id' => $staff->user_id, 'permissions' => $staff->stock_permissions]]);
    }

    public function reverseTransaction(Request $request, int $transactionId, InventoryLedgerService $ledger)
    {
        $data = $request->validate(['reason' => 'required|string|max:500']);
        return response()->json(['data' => $ledger->reverseTransaction($transactionId, $data['reason'], $request->user()->user_id)], 201);
    }
}
