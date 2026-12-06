<?php

namespace App\Services;

use App\Exceptions\StockUnavailableException;
use App\Models\Ingredient;
use App\Models\IngredientReservation;
use App\Models\IngredientReservationAllocation;
use App\Models\IngredientStock;
use App\Models\IngredientStockLot;
use App\Models\IngredientStockTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Immutable movement ledger backed by receipt and adjustment lots in g/ml. */
class InventoryLedgerService
{
    /** Read-only, reconciled quantity that can still be reserved before expiry. */
    public function availableStockQuantity(int $ingredientId): float
    {
        $stock = IngredientStock::where('ingredient_id', $ingredientId)->orderBy('ingredient_stock_id')->first();
        if (!$stock) return 0.0;
        $lots = IngredientStockLot::where('ingredient_stock_id', $stock->ingredient_stock_id)->get();
        $lotTotal = (float) $lots->sum('quantity_remaining');
        if ($lots->isEmpty() || abs($lotTotal - (float) $stock->quantity_left) > 0.0005) return 0.0;
        $usableLots = $lots->filter(fn ($lot) => !$lot->expiry_date || !$lot->expiry_date->lt(today()));
        $usableIds = $usableLots->pluck('inventory_lot_id');
        $heldAllocated = (float) IngredientReservationAllocation::whereIn('inventory_lot_id', $usableIds)->where('status', 'active')->sum('quantity');
        $heldLegacy = (float) IngredientReservation::where('ingredient_id', $ingredientId)->where('status', 'active')->whereDoesntHave('allocations')->sum('quantity');
        return max(0.0, round((float) $usableLots->sum('quantity_remaining') - $heldAllocated - $heldLegacy, 3));
    }

    /** @param array<int, int|string> $ingredientIds @return array<int, float> */
    public function availableStockQuantities(array $ingredientIds): array
    {
        $ids = collect($ingredientIds)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->sort()->values();
        if ($ids->isEmpty()) return [];

        $stocks = IngredientStock::whereIn('ingredient_id', $ids)->get()->keyBy('ingredient_id');
        $stockIds = $stocks->pluck('ingredient_stock_id');
        $lots = IngredientStockLot::whereIn('ingredient_stock_id', $stockIds)->get()->groupBy('ingredient_stock_id');
        $lotIds = $lots->flatten()->pluck('inventory_lot_id');
        $heldByLot = IngredientReservationAllocation::whereIn('inventory_lot_id', $lotIds)
            ->where('status', 'active')->selectRaw('inventory_lot_id, SUM(quantity) AS held')
            ->groupBy('inventory_lot_id')->pluck('held', 'inventory_lot_id');
        $legacyHeld = IngredientReservation::query()->whereIn('ingredient_id', $ids)->where('status', 'active')
            ->whereDoesntHave('allocations')->selectRaw('ingredient_id, SUM(quantity) AS held')
            ->groupBy('ingredient_id')->pluck('held', 'ingredient_id');

        $available = [];
        foreach ($ids as $id) {
            $stock = $stocks->get($id);
            $stockLots = $stock ? $lots->get($stock->ingredient_stock_id, collect()) : collect();
            $lotTotal = (float) $stockLots->sum('quantity_remaining');
            if (!$stock || $stockLots->isEmpty() || abs($lotTotal - (float) $stock->quantity_left) > 0.0005) {
                $available[$id] = 0.0;
                continue;
            }
            $usableLots = $stockLots->filter(fn ($lot) => !$lot->expiry_date || !$lot->expiry_date->lt(today()));
            $usableTotal = (float) $usableLots->sum('quantity_remaining');
            $held = (float) $usableLots->sum(fn ($lot) => (float) ($heldByLot[$lot->inventory_lot_id] ?? 0));
            $available[$id] = max(0.0, round($usableTotal - $held - (float) ($legacyHeld[$id] ?? 0), 3));
        }
        return $available;
    }

    public function receivePurchase(int $ingredientId, float $purchaseQuantity, string $purchaseUnit, float $purchaseCost, ?int $actorId, ?string $referenceCode = null, ?string $batchCode = null, ?string $expiryDate = null, string $reason = 'Received purchase'): IngredientStockTransaction
    {
        return DB::transaction(function () use ($ingredientId, $purchaseQuantity, $purchaseUnit, $purchaseCost, $actorId, $referenceCode, $batchCode, $expiryDate, $reason) {
            $ingredient = Ingredient::whereKey($ingredientId)->lockForUpdate()->firstOrFail();
            $factor = (float) $ingredient->purchase_to_stock_factor;
            if ($ingredient->approval_status !== 'approved' || $ingredient->purchase_unit !== $purchaseUnit
                || $factor <= 0 || $purchaseQuantity <= 0 || !is_finite($purchaseQuantity)
                || $purchaseCost < 0 || !in_array($ingredient->quantity_unit, ['g', 'ml'], true)) {
                throw ValidationException::withMessages(['receipt' => 'Approved purchase unit, conversion factor, quantity and cost are required.']);
            }
            $unit = (string) $ingredient->quantity_unit;
            $received = round($purchaseQuantity * $factor, 3);
            $stock = $this->stockFor($ingredient, $unit);
            $this->assertLotInvariant($stock);
            $lot = IngredientStockLot::create([
                'ingredient_stock_id' => $stock->ingredient_stock_id, 'lot_type' => 'purchase',
                'batch_code' => $batchCode, 'received_at' => now(), 'expiry_date' => $expiryDate,
                'purchase_quantity' => $purchaseQuantity, 'purchase_unit' => $purchaseUnit, 'purchase_to_stock_factor' => $factor,
                'purchase_cost' => $purchaseCost, 'quantity_received' => $received,
                'quantity_remaining' => $received, 'cost_per_stock_unit' => $purchaseCost / $received,
                'created_by' => $actorId,
            ]);
            return $this->recordMovement($ingredient, $stock, $lot, 'receipt', $received, $actorId,
                $reason, $referenceCode, (float) $lot->cost_per_stock_unit);
        });
    }

    public function issue(int $ingredientId, float $quantity, string $unit, string $reason, ?int $actorId, ?string $referenceCode = null): IngredientStockTransaction
    {
        if (!in_array($reason, ['waste_damage', 'waste_expired', 'internal_use', 'supplier_return'], true)) {
            throw ValidationException::withMessages(['reason' => 'Choose a specific stock issue reason.']);
        }
        return DB::transaction(function () use ($ingredientId, $quantity, $unit, $reason, $actorId, $referenceCode) {
            $ingredient = Ingredient::whereKey($ingredientId)->lockForUpdate()->firstOrFail();
            $stock = $this->stockFor($ingredient, $unit);
            $allLots = $this->lockedLots($stock);
            $availableLots = $this->availableLotsFrom($allLots, includeExpired: true);
            $this->assertLotInvariant($stock, $availableLots);
            $remaining = $reason === 'waste_expired'
                ? $availableLots->filter(fn ($row) => $row->lot->expiry_date && $row->lot->expiry_date->lt(today()))->values()
                : $this->availableLotsFrom($allLots);
            $this->assertAvailable($ingredient, $quantity, $unit, $remaining->sum('available'));
            return $this->deductFromLots($ingredient, $stock, $remaining, $quantity, 'issue', $actorId, $reason, $referenceCode);
        });
    }

    public function adjustToCount(int $ingredientId, float $countedQuantity, string $unit, string $reason, ?int $actorId, ?string $referenceCode = null): ?IngredientStockTransaction
    {
        if (trim($reason) === '' || !is_finite($countedQuantity) || $countedQuantity < 0) {
            throw ValidationException::withMessages(['reason' => 'A non-negative counted quantity and an adjustment reason are required.']);
        }
        return DB::transaction(function () use ($ingredientId, $countedQuantity, $unit, $reason, $actorId, $referenceCode) {
            $ingredient = Ingredient::whereKey($ingredientId)->lockForUpdate()->firstOrFail();
            $stock = $this->stockFor($ingredient, $unit);
            $lots = $this->lockedLots($stock);
            $lotTotal = (float) $lots->sum('quantity_remaining');
            if (abs($lotTotal - (float) $stock->quantity_left) > 0.0005) {
                $this->reconcileCacheForCount($stock, $lotTotal, $actorId, $reason, $referenceCode);
                $lots = $this->lockedLots($stock);
            }
            $before = (float) $stock->quantity_left;
            $difference = round($countedQuantity - $before, 3);
            if (abs($difference) < 0.0005) return null;
            $held = (float) IngredientReservation::where('ingredient_id', $ingredientId)->where('status', 'active')->sum('quantity');
            if ($countedQuantity + 0.0005 < $held) {
                throw ValidationException::withMessages(['counted_quantity' => 'Counted stock cannot be below the quantity held for orders. Resolve active holds first.']);
            }
            if ($difference > 0) {
                $lot = IngredientStockLot::create([
                    'ingredient_stock_id' => $stock->ingredient_stock_id, 'lot_type' => 'count_adjustment',
                    'received_at' => now(), 'quantity_received' => $difference, 'quantity_remaining' => $difference,
                    'created_by' => $actorId,
                ]);
                return $this->recordMovement($ingredient, $stock, $lot, 'inventory_adjustment', $difference, $actorId, $reason, $referenceCode);
            }
            // A physical count reconciles actual on-hand, including expired stock;
            // expiration only excludes lots from reservations and ordinary issues.
            $available = $this->availableLotsFrom($lots, includeExpired: true);
            $this->assertAvailable($ingredient, abs($difference), $unit, $available->sum('available'));
            return $this->deductFromLots($ingredient, $stock, $available, abs($difference), 'inventory_adjustment', $actorId, $reason, $referenceCode);
        });
    }

    /**
     * Requirements may be aggregated by ingredient for legacy callers, or carry
     * order_item_id per line for immutable item-level lot/cost attribution.
     * @param array<int,array{ingredient_id:int,quantity:numeric,unit:string,name?:string,order_item_id?:int}> $requirements
     */
    public function reserve(string $orderId, array $requirements, ?int $actorId = null, ?string $requiredUntil = null): void
    {
        DB::transaction(function () use ($orderId, $requirements, $actorId, $requiredUntil): void {
            Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
            $existing = IngredientReservation::where('order_id', $orderId)->orderBy('ingredient_id')->lockForUpdate()->get();
            if ($existing->isNotEmpty()) {
                if ($existing->contains(fn ($row) => $row->status === 'consumed')) throw ValidationException::withMessages(['order' => 'Consumed inventory for this order cannot be reserved again.']);
                return;
            }

            $normalized = $this->normalize($requirements);
            $itemIds = collect($normalized)->flatMap(fn ($line) => collect($line['lines'])->pluck('order_item_id'))->filter()->unique()->values();
            if ($itemIds->isNotEmpty()) {
                $ownedIds = OrderItem::where('order_id', $orderId)->whereIn('order_item_id', $itemIds)->lockForUpdate()->pluck('order_item_id')->map(fn ($id) => (int) $id);
                if ($ownedIds->count() !== $itemIds->count()) throw ValidationException::withMessages(['ingredients' => 'Each order item attribution must belong to the reserved order.']);
            }
            $ingredients = Ingredient::whereIn('ingredient_id', array_keys($normalized))->orderBy('ingredient_id')->lockForUpdate()->get()->keyBy('ingredient_id');
            $stocks = [];
            foreach ($normalized as $id => $line) {
                $ingredient = $ingredients->get($id);
                if (!$ingredient || $ingredient->approval_status !== 'approved' || $ingredient->quantity_unit !== $line['unit']) {
                    throw ValidationException::withMessages(['ingredients' => "Ingredient {$line['name']} is not approved for inventory use."]);
                }
                $stock = $this->stockFor($ingredient, $line['unit']);
                $this->assertLotInvariant($stock);
                $stocks[$id] = $stock;
            }

            // Lock every aggregate first, then every lot by stable primary-key order.
            // This is the same lock hierarchy used by consume and avoids cross-order deadlocks.
            $lockedLots = IngredientStockLot::whereIn('ingredient_stock_id', collect($stocks)->pluck('ingredient_stock_id'))
                ->orderBy('inventory_lot_id')->lockForUpdate()->get()->groupBy('ingredient_stock_id');
            $availableByIngredient = [];
            $issues = [];
            foreach ($normalized as $id => $line) {
                $available = $this->availableLotsFrom($lockedLots->get($stocks[$id]->ingredient_stock_id, collect()), requiredUntil: $requiredUntil);
                $this->assertLotInvariant($stocks[$id], $available);
                $availableByIngredient[$id] = $available;
                $availableQuantity = (float) $available->sum('available');
                if ($line['quantity'] > $availableQuantity + 0.0005) {
                    $issues[] = ['ingredient_id' => $id, 'ingredient_name' => $line['name'], 'requested' => $line['quantity'], 'available' => max(0, $availableQuantity), 'unit' => $line['unit']];
                }
            }
            if ($issues) throw new StockUnavailableException($issues, 'Insufficient available ingredient stock.');

            foreach ($normalized as $id => $line) {
                $reservation = IngredientReservation::create([
                    'order_id' => $orderId, 'ingredient_id' => $id, 'unit_code' => $line['unit'],
                    'quantity' => $line['quantity'], 'status' => 'active', 'reserved_by' => $actorId,
                ]);
                $leftTotal = 0.0;
                $remainingByLot = $availableByIngredient[$id]->mapWithKeys(fn ($row) => [$row->lot->inventory_lot_id => (float) $row->available])->all();
                foreach ($line['lines'] as $requirementLine) {
                    $left = $requirementLine['quantity'];
                    foreach ($availableByIngredient[$id] as $lotRow) {
                        if ($left <= 0.0005) break;
                        $lotId = (int) $lotRow->lot->inventory_lot_id;
                        $allocationQuantity = min($left, (float) ($remainingByLot[$lotId] ?? 0));
                        if ($allocationQuantity <= 0) continue;
                        IngredientReservationAllocation::create([
                            'reservation_id' => $reservation->reservation_id,
                            'inventory_lot_id' => $lotId,
                            'order_item_id' => $requirementLine['order_item_id'],
                            'quantity' => round($allocationQuantity, 3),
                            'cost_per_stock_unit_snapshot' => $lotRow->lot->cost_per_stock_unit,
                            'status' => 'active',
                        ]);
                        $remainingByLot[$lotId] = round($remainingByLot[$lotId] - $allocationQuantity, 3);
                        $left = round($left - $allocationQuantity, 3);
                    }
                    $leftTotal = round($leftTotal + $left, 3);
                }
                if ($leftTotal > 0.0005) throw new StockUnavailableException([['ingredient_id' => $id, 'requested' => $line['quantity'], 'available' => $line['quantity'] - $leftTotal, 'unit' => $line['unit']]], 'Lot quantities changed while reserving stock.');
            }
        });
    }

    public function release(string $orderId, string $reason, ?int $actorId = null): void
    {
        DB::transaction(function () use ($orderId, $reason, $actorId): void {
            $reservations = IngredientReservation::with('allocations')->where('order_id', $orderId)->where('status', 'active')->orderBy('ingredient_id')->lockForUpdate()->get();
            foreach ($reservations as $reservation) {
                foreach ($reservation->allocations as $allocation) {
                    if ($allocation->status !== 'active') continue;
                    $allocation->status = 'released'; $allocation->released_at = now(); $allocation->save();
                }
                $reservation->status = 'released'; $reservation->release_reason = $reason;
                $reservation->released_by = $actorId; $reservation->released_at = now(); $reservation->save();
            }
        });
    }

    public function consume(string $orderId, ?int $actorId = null): void
    {
        DB::transaction(function () use ($orderId, $actorId): void {
            $reservations = IngredientReservation::with('allocations.lot.stock.ingredient')->where('order_id', $orderId)->orderBy('ingredient_id')->lockForUpdate()->get();
            if ($reservations->isEmpty() || $reservations->every(fn ($row) => $row->status === 'consumed')) return;
            if ($reservations->contains(fn ($row) => $row->status !== 'active')) throw ValidationException::withMessages(['order' => 'The order reservation is not active and cannot be consumed.']);

            $ingredientIds = $reservations->pluck('ingredient_id')->unique()->sort()->values();
            IngredientStock::whereIn('ingredient_id', $ingredientIds)->orderBy('ingredient_id')->lockForUpdate()->get();
            $lotIds = $reservations->flatMap(fn ($r) => $r->allocations->pluck('inventory_lot_id'))->unique()->sort()->values();
            $lockedLots = IngredientStockLot::whereIn('inventory_lot_id', $lotIds)->orderBy('inventory_lot_id')->lockForUpdate()->get()->keyBy('inventory_lot_id');
            foreach ($reservations as $reservation) {
                $allocated = (float) $reservation->allocations->where('status', 'active')->sum('quantity');
                if (abs($allocated - (float) $reservation->quantity) > 0.0005) throw ValidationException::withMessages(['order' => 'The reservation has no complete lot allocation. Reconcile before cooking.']);
                foreach ($reservation->allocations as $allocation) {
                    if ($allocation->status !== 'active') continue;
                    $lot = $lockedLots->get($allocation->inventory_lot_id);
                    if (!$lot || (float) $lot->quantity_remaining + 0.0005 < (float) $allocation->quantity) {
                        throw new StockUnavailableException([['ingredient_id' => $reservation->ingredient_id, 'requested' => (float) $allocation->quantity, 'available' => (float) ($lot?->quantity_remaining ?? 0), 'unit' => $reservation->unit_code]], 'Reserved lot stock is no longer present.');
                    }
                    if ($lot->expiry_date && $lot->expiry_date->lt(today())) {
                        throw ValidationException::withMessages(['order' => 'A reserved lot expired before cooking. Resolve the reservation before starting kitchen work.']);
                    }
                    $stock = IngredientStock::whereKey($lot->ingredient_stock_id)->lockForUpdate()->firstOrFail();
                    $this->assertLotInvariant($stock);
                    $ingredient = $stock->ingredient;
                    $qty = (float) $allocation->quantity;
                    $lot->quantity_remaining = round((float) $lot->quantity_remaining - $qty, 3); $lot->save();
                    $this->recordMovement($ingredient, $stock, $lot, 'consumption', -$qty, $actorId, 'Order cooking started', $orderId, $allocation->cost_per_stock_unit_snapshot, null, $orderId);
                    $allocation->status = 'consumed'; $allocation->consumed_at = now(); $allocation->save();
                }
                $reservation->status = 'consumed'; $reservation->consumed_by = $actorId; $reservation->consumed_at = now(); $reservation->save();
            }
        });
    }

    public function reverseTransaction(int $transactionId, string $reason, ?int $actorId): IngredientStockTransaction
    {
        if (trim($reason) === '') throw ValidationException::withMessages(['reason' => 'A correction reason is required.']);
        return DB::transaction(function () use ($transactionId, $reason, $actorId) {
            $original = IngredientStockTransaction::whereKey($transactionId)->lockForUpdate()->firstOrFail();
            if (IngredientStockTransaction::where('reverses_transaction_id', $transactionId)->exists()) throw ValidationException::withMessages(['transaction' => 'This transaction has already been reversed.']);
            $originalLot = $original->lot;
            if (!$originalLot) throw ValidationException::withMessages(['transaction' => 'This legacy movement has no lot and cannot be reversed automatically. Use a physical count adjustment.']);
            $stock = IngredientStock::whereKey($original->ingredient_stock_id)->lockForUpdate()->firstOrFail();
            $ingredient = Ingredient::whereKey($stock->ingredient_id)->lockForUpdate()->firstOrFail();
            $delta = (float) $original->quantity_before - (float) $original->quantity_after;
            if ($delta > 0) {
                $lot = IngredientStockLot::create([
                    'ingredient_stock_id' => $stock->ingredient_stock_id, 'lot_type' => 'reversal', 'batch_code' => $originalLot->batch_code,
                    'received_at' => now(), 'expiry_date' => $originalLot->expiry_date, 'quantity_received' => $delta,
                    'quantity_remaining' => $delta, 'cost_per_stock_unit' => $originalLot->cost_per_stock_unit, 'created_by' => $actorId,
                ]);
                return $this->recordMovement($ingredient, $stock, $lot, 'reversal', $delta, $actorId, $reason, $original->reference_code, $originalLot->cost_per_stock_unit, $transactionId, $original->order_id);
            }
            $quantity = abs($delta);
            $held = (float) $originalLot->allocations()->where('status', 'active')->sum('quantity');
            if ((float) $originalLot->quantity_remaining - $held + 0.0005 < $quantity) throw ValidationException::withMessages(['transaction' => 'The original receipt lot has already been used or reserved and cannot be reversed.']);
            if ((float) $originalLot->quantity_remaining + 0.0005 < $quantity) throw ValidationException::withMessages(['transaction' => 'The original lot no longer has enough unconsumed quantity to reverse this receipt.']);
            $originalLot->quantity_remaining = round((float) $originalLot->quantity_remaining - $quantity, 3); $originalLot->save();
            return $this->recordMovement($ingredient, $stock, $originalLot, 'reversal', -$quantity, $actorId, $reason, $original->reference_code, $originalLot->cost_per_stock_unit, $transactionId, $original->order_id);
        });
    }

    public function averageReceiptCost(int $ingredientId): ?float
    {
        $receipts = IngredientStockTransaction::query()->whereHas('stock', fn ($q) => $q->where('ingredient_id', $ingredientId))
            ->where('transaction_type', 'receipt')->whereNotNull('cost_per_stock_unit')->get(['quantity', 'cost_per_stock_unit']);
        $quantity = (float) $receipts->sum('quantity');
        return $quantity > 0 ? $receipts->sum(fn ($row) => (float) $row->quantity * (float) $row->cost_per_stock_unit) / $quantity : null;
    }

    /**
     * Immutable lot-cost snapshot for one order item. Totals are null when one
     * or more allocations lack a receipt cost (for example, a count adjustment lot).
     * `total_cost` covers the original allocation snapshot; `consumed_total_cost`
     * reflects only allocations actually consumed by cooking.
     */
    public function orderItemCostSnapshot(int $orderItemId): array
    {
        $allocations = IngredientReservationAllocation::query()
            ->where('order_item_id', $orderItemId)
            ->with(['reservation', 'lot.stock.ingredient'])
            ->orderBy('allocation_id')->get();
        $rows = $allocations->map(function (IngredientReservationAllocation $allocation): array {
            $ingredient = $allocation->lot?->stock?->ingredient;
            $unitCost = $allocation->cost_per_stock_unit_snapshot === null ? null : (float) $allocation->cost_per_stock_unit_snapshot;
            $quantity = (float) $allocation->quantity;
            return [
                'allocation_id' => (int) $allocation->allocation_id,
                'reservation_id' => (int) $allocation->reservation_id,
                'ingredient_id' => (int) ($allocation->reservation?->ingredient_id ?? $ingredient?->ingredient_id ?? 0),
                'ingredient_name_vi' => $ingredient?->ingredient_name_vi,
                'ingredient_name_en' => $ingredient?->ingredient_name,
                'inventory_lot_id' => (int) $allocation->inventory_lot_id,
                'batch_code' => $allocation->lot?->batch_code,
                'expiry_date' => $allocation->lot?->expiry_date?->toDateString(),
                'quantity' => $quantity,
                'unit' => $allocation->reservation?->unit_code,
                'cost_per_stock_unit' => $unitCost,
                'extended_cost' => $unitCost === null ? null : round($quantity * $unitCost, 4),
                'status' => $allocation->status,
            ];
        });
        $sumKnown = fn ($rows) => round($rows->filter(fn ($row) => $row['extended_cost'] !== null)->sum('extended_cost'), 4);
        $hasUnknown = fn ($rows) => $rows->contains(fn ($row) => $row['extended_cost'] === null);
        $consumed = $rows->where('status', 'consumed')->values();
        return [
            'order_item_id' => $orderItemId,
            'total_cost' => $rows->isEmpty() || $hasUnknown($rows) ? null : $sumKnown($rows),
            'known_cost_total' => $sumKnown($rows),
            'cost_complete' => $rows->isNotEmpty() && !$hasUnknown($rows),
            'consumed_total_cost' => $consumed->isEmpty() || $hasUnknown($consumed) ? null : $sumKnown($consumed),
            'consumed_cost_complete' => $consumed->isNotEmpty() && !$hasUnknown($consumed),
            'allocations' => $rows->all(),
        ];
    }

    private function normalize(array $requirements): array
    {
        $normalized = [];
        foreach ($requirements as $row) {
            $id = (int) ($row['ingredient_id'] ?? 0); $quantity = (float) ($row['quantity'] ?? 0); $unit = (string) ($row['unit'] ?? '');
            if ($id < 1 || !is_finite($quantity) || $quantity <= 0 || !in_array($unit, ['g', 'ml'], true)) throw ValidationException::withMessages(['ingredients' => 'Inventory lines require an ingredient and a positive quantity in g or ml.']);
            if (isset($normalized[$id]) && $normalized[$id]['unit'] !== $unit) throw ValidationException::withMessages(['ingredients' => 'An ingredient cannot use multiple stock units.']);
            $normalized[$id] ??= ['quantity' => 0.0, 'unit' => $unit, 'name' => (string) ($row['name'] ?? "Ingredient {$id}"), 'lines' => []];
            $orderItemId = isset($row['order_item_id']) ? (int) $row['order_item_id'] : null;
            if ($orderItemId !== null && $orderItemId < 1) throw ValidationException::withMessages(['ingredients' => 'Order item attribution must be a positive identifier.']);
            $lineKey = $orderItemId === null ? 'legacy' : 'item:' . $orderItemId;
            $existingLine = collect($normalized[$id]['lines'])->search(fn ($line) => $line['key'] === $lineKey);
            if ($existingLine === false) {
                $normalized[$id]['lines'][] = ['key' => $lineKey, 'order_item_id' => $orderItemId, 'quantity' => $quantity];
            } else {
                $normalized[$id]['lines'][$existingLine]['quantity'] = round($normalized[$id]['lines'][$existingLine]['quantity'] + $quantity, 3);
            }
            $normalized[$id]['quantity'] = round($normalized[$id]['quantity'] + $quantity, 3);
        }
        foreach ($normalized as &$line) {
            usort($line['lines'], fn ($a, $b) => ($a['order_item_id'] ?? 0) <=> ($b['order_item_id'] ?? 0));
            foreach ($line['lines'] as &$requirementLine) unset($requirementLine['key']);
            unset($requirementLine);
        }
        unset($line);
        ksort($normalized); return $normalized;
    }

    private function stockFor(Ingredient $ingredient, string $unit): IngredientStock
    {
        if (!in_array($unit, ['g', 'ml'], true) || $unit !== $ingredient->quantity_unit) throw ValidationException::withMessages(['unit' => 'The ingredient standard unit must be g or ml.']);
        $stock = IngredientStock::firstOrCreate(['ingredient_id' => $ingredient->ingredient_id, 'unit_code' => $unit], ['ingredient_key' => $ingredient->ingredient_key, 'ingredient_name' => $ingredient->ingredient_name ?? '', 'quantity_left' => 0]);
        return IngredientStock::whereKey($stock->getKey())->lockForUpdate()->firstOrFail();
    }

    private function lockedLots(IngredientStock $stock): Collection
    {
        return IngredientStockLot::where('ingredient_stock_id', $stock->ingredient_stock_id)->orderBy('inventory_lot_id')->lockForUpdate()->get();
    }

    private function assertLotInvariant(IngredientStock $stock, ?Collection $available = null): void
    {
        $lots = $available ? $available->pluck('lot') : $this->lockedLots($stock);
        $lotTotal = (float) $lots->sum('quantity_remaining');
        if (abs($lotTotal - (float) $stock->quantity_left) > 0.0005) {
            throw ValidationException::withMessages(['inventory' => 'Lot totals do not match the stock balance. Run a physical count with a reason to reconcile before continuing.']);
        }
    }

    private function reconcileCacheForCount(IngredientStock $stock, float $lotTotal, ?int $actorId, string $reason, ?string $referenceCode): void
    {
        $before = (float) $stock->quantity_left;
        $stock->quantity_left = round($lotTotal, 3); $stock->save();
        IngredientStockTransaction::create([
            'ingredient_stock_id' => $stock->ingredient_stock_id, 'actor_user_id' => $actorId,
            'transaction_type' => 'inventory_reconciliation', 'ingredient_name' => $stock->ingredient?->ingredient_name_vi ?: $stock->ingredient?->ingredient_name,
            'unit_code' => $stock->unit_code, 'quantity' => abs($lotTotal - $before), 'quantity_deducted' => max(0, $before - $lotTotal),
            'quantity_before' => $before, 'quantity_after' => round($lotTotal, 3), 'reason' => $reason,
            'reference_code' => $referenceCode, 'created_at' => now(),
        ]);
    }

    private function availableLots(IngredientStock $stock): Collection
    {
        return $this->availableLotsFrom($this->lockedLots($stock));
    }

    private function availableLotsFrom(Collection $lots, bool $includeExpired = false, ?string $requiredUntil = null): Collection
    {
        $ids = $lots->pluck('inventory_lot_id');
        $allocated = IngredientReservationAllocation::whereIn('inventory_lot_id', $ids)->where('status', 'active')->selectRaw('inventory_lot_id, SUM(quantity) AS held')->groupBy('inventory_lot_id')->pluck('held', 'inventory_lot_id');
        $expiryCutoff = $requiredUntil ? \Illuminate\Support\Carbon::parse($requiredUntil)->startOfDay() : today();
        $rows = $lots->map(function ($lot) use ($allocated, $includeExpired, $expiryCutoff) {
            $expired = $lot->expiry_date && $lot->expiry_date->lt($expiryCutoff);
            $available = !$includeExpired && $expired ? 0 : max(0, (float) $lot->quantity_remaining - (float) ($allocated[$lot->inventory_lot_id] ?? 0));
            return (object) ['lot' => $lot, 'available' => $available];
        });
        $ordered = $rows->sort(function ($a, $b) {
            $aExpiry = $a->lot->expiry_date?->format('Y-m-d'); $bExpiry = $b->lot->expiry_date?->format('Y-m-d');
            if ($aExpiry !== $bExpiry) { if ($aExpiry === null) return 1; if ($bExpiry === null) return -1; return $aExpiry <=> $bExpiry; }
            return $a->lot->received_at <=> $b->lot->received_at ?: $a->lot->inventory_lot_id <=> $b->lot->inventory_lot_id;
        })->values();
        if ($lots->isNotEmpty()) {
            $legacyHeld = (float) IngredientReservation::where('ingredient_id', $lots->first()->stock->ingredient_id)
                ->where('status', 'active')->whereDoesntHave('allocations')->sum('quantity');
            foreach ($ordered as $row) {
                if ($legacyHeld <= 0.0005) break;
                $deduction = min($legacyHeld, $row->available);
                $row->available = round($row->available - $deduction, 3);
                $legacyHeld = round($legacyHeld - $deduction, 3);
            }
        }
        return $ordered;
    }

    private function assertAvailable(Ingredient $ingredient, float $quantity, string $unit, float $available): void
    {
        if (!is_finite($quantity) || $quantity <= 0 || $unit !== $ingredient->quantity_unit) throw ValidationException::withMessages(['quantity' => 'Use a positive quantity in the ingredient standard unit.']);
        if ($quantity > $available + 0.0005) throw new StockUnavailableException([['ingredient_id' => $ingredient->ingredient_id, 'available' => max(0, $available), 'requested' => $quantity, 'unit' => $unit]], 'The movement would exceed available lot stock.');
    }

    private function deductFromLots(Ingredient $ingredient, IngredientStock $stock, Collection $lots, float $quantity, string $type, ?int $actorId, string $reason, ?string $referenceCode): IngredientStockTransaction
    {
        $left = $quantity; $last = null;
        foreach ($lots as $row) {
            if ($left <= 0.0005) break;
            $amount = min($left, (float) $row->available); if ($amount <= 0) continue;
            $lot = $row->lot; $lot->quantity_remaining = round((float) $lot->quantity_remaining - $amount, 3); $lot->save();
            $last = $this->recordMovement($ingredient, $stock, $lot, $type, -$amount, $actorId, $reason, $referenceCode, $lot->cost_per_stock_unit);
            $left = round($left - $amount, 3);
        }
        if ($left > 0.0005) throw new StockUnavailableException([['ingredient_id' => $ingredient->ingredient_id, 'available' => $quantity - $left, 'requested' => $quantity, 'unit' => $ingredient->quantity_unit]], 'The movement could not be allocated to available lots.');
        return $last;
    }

    private function recordMovement(Ingredient $ingredient, IngredientStock $stock, IngredientStockLot $lot, string $type, float $delta, ?int $actorId, string $reason, ?string $referenceCode, ?float $costPerUnit = null, ?int $reversesId = null, ?string $orderId = null): IngredientStockTransaction
    {
        $before = (float) $stock->quantity_left; $after = round($before + $delta, 3);
        if ($after < -0.0005) throw new StockUnavailableException([['ingredient_id' => $ingredient->ingredient_id, 'available' => max(0, $before), 'requested' => abs($delta), 'unit' => $stock->unit_code]], 'The movement would make aggregate stock negative.');
        $stock->quantity_left = max(0, $after); $stock->save();
        return IngredientStockTransaction::create([
            'order_id' => $orderId, 'ingredient_stock_id' => $stock->ingredient_stock_id, 'inventory_lot_id' => $lot->inventory_lot_id,
            'actor_user_id' => $actorId, 'transaction_type' => $type, 'ingredient_name' => $ingredient->ingredient_name_vi ?: $ingredient->ingredient_name,
            'unit_code' => $stock->unit_code, 'quantity' => abs($delta), 'quantity_deducted' => max(0, -$delta),
            'quantity_before' => $before, 'quantity_after' => max(0, $after), 'cost_per_stock_unit' => $costPerUnit,
            'reason' => $reason, 'reference_code' => $referenceCode, 'reverses_transaction_id' => $reversesId, 'created_at' => now(),
        ]);
    }
}
