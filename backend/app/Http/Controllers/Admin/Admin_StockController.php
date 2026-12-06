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
    public function ingredientsByDate(Request $request)
    {
        $rows = Ingredient::query()->orderBy('ingredient_name_vi')->get()->map(function (Ingredient $ingredient) {
            $stock = IngredientStock::where('ingredient_id', $ingredient->ingredient_id)->where('unit_code', $ingredient->quantity_unit)->first();
            $reserved = (float) IngredientReservation::where('ingredient_id', $ingredient->ingredient_id)->where('status', 'active')->sum('quantity');
            $available = app(InventoryLedgerService::class)->availableStockQuantity((int) $ingredient->ingredient_id);
            return [
                'ingredient_id' => $ingredient->ingredient_id,
                'ingredient_key' => $ingredient->ingredient_key,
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
        $history = IngredientStockTransaction::with(['stock.ingredient', 'order.user', 'lot'])
            ->orderByDesc('created_at')->limit(500)->get()->map(fn ($transaction) => [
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
                'extended_cost' => $transaction->cost_per_stock_unit === null ? null : round((float) $transaction->quantity * (float) $transaction->cost_per_stock_unit, 2),
                'unit_code' => $transaction->unit_code,
                'reason' => $transaction->reason,
                'reference_code' => $transaction->reference_code,
                'actor' => $transaction->actor_user_id,
                'inventory_lot_id' => $transaction->inventory_lot_id,
                'batch_code' => $transaction->lot?->batch_code,
                'expiry_date' => $transaction->lot?->expiry_date?->toDateString(),
                'created_at' => $transaction->created_at,
            ]);
        return response()->json(['data' => $history, 'date' => null]);
    }

    public function receive(Request $request, InventoryLedgerService $ledger)
    {
        $data = $request->validate(['ingredient_id' => 'required|integer|exists:ingredients,ingredient_id', 'purchase_quantity' => 'required|numeric|gt:0', 'purchase_unit' => 'required|string|max:32', 'purchase_cost' => 'required|numeric|min:0', 'reference_code' => 'nullable|string|max:100', 'batch_code' => 'nullable|string|max:100', 'expiry_date' => 'nullable|date']);
        $transaction = $ledger->receivePurchase((int) $data['ingredient_id'], (float) $data['purchase_quantity'], $data['purchase_unit'], (float) $data['purchase_cost'], $request->user()->user_id, $data['reference_code'] ?? null, $data['batch_code'] ?? null, $data['expiry_date'] ?? null);
        return response()->json(['data' => $transaction], 201);
    }

    public function issue(Request $request, InventoryLedgerService $ledger)
    {
        $data = $request->validate(['ingredient_id' => 'required|integer|exists:ingredients,ingredient_id', 'quantity' => 'required|numeric|gt:0', 'unit' => 'required|in:g,ml', 'reason' => 'required|in:waste_damage,waste_expired,internal_use,supplier_return', 'reference_code' => 'nullable|string|max:100']);
        return response()->json(['data' => $ledger->issue((int) $data['ingredient_id'], (float) $data['quantity'], $data['unit'], $data['reason'], $request->user()->user_id, $data['reference_code'] ?? null)], 201);
    }

    public function adjust(Request $request, InventoryLedgerService $ledger)
    {
        $data = $request->validate(['ingredient_id' => 'required|integer|exists:ingredients,ingredient_id', 'counted_quantity' => 'required|numeric|min:0', 'unit' => 'required|in:g,ml', 'reason' => 'required|string|max:500', 'reference_code' => 'nullable|string|max:100']);
        $transaction = $ledger->adjustToCount((int) $data['ingredient_id'], (float) $data['counted_quantity'], $data['unit'], $data['reason'], $request->user()->user_id, $data['reference_code'] ?? null);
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
