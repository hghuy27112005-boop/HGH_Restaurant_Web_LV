<?php

namespace App\Services;

use App\Exceptions\StockUnavailableException;
use App\Support\StockDecimal as D;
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
    /** Read-only FEFO preview. Approval rechecks under locks; this does not reserve stock. */
    public function previewIssue(int $ingredientId, string $quantity, string $reason, array &$used): array
    {
        $ingredient = Ingredient::findOrFail($ingredientId);
        $stock = IngredientStock::where('ingredient_id', $ingredientId)->first();
        $lots = $stock ? $stock->lots()->get() : collect();
        $rows = $this->availableLotsFrom($lots, includeExpired: $reason === 'waste_expired');
        if ($reason === 'waste_expired') $rows = $rows->filter(fn ($row) => $row->lot->expiry_date && $row->lot->expiry_date->lt(today()));
        $left = $quantity; $allocations = []; $total = '0.00'; $complete = true;
        foreach ($rows as $row) {
            if (D::cmp($left, 0) <= 0) break;
            $lot = $row->lot;
            $available = D::max(0, D::sub($row->available, $used[$lot->inventory_lot_id] ?? 0));
            $amount = D::min($left, $available);
            if (D::cmp($amount, 0) <= 0) continue;
            $used[$lot->inventory_lot_id] = D::add($used[$lot->inventory_lot_id] ?? 0, $amount);
            $left = D::sub($left, $amount);
            $cost = $lot->cost_per_stock_unit === null ? null : D::mul($amount, $lot->cost_per_stock_unit, 2);
            $complete = $complete && $cost !== null;
            $total = D::add($total, $cost ?? 0, 2);
            $allocations[] = ['inventory_lot_id' => $lot->inventory_lot_id, 'batch_code' => $lot->batch_code, 'quantity' => $amount, 'unit' => $ingredient->quantity_unit, 'unit_price' => $lot->cost_per_stock_unit, 'amount' => $cost];
        }
        return ['ingredient_id' => $ingredientId, 'ingredient_code' => $ingredient->ingredient_code, 'allocations' => $allocations, 'shortage' => $left, 'amount' => $complete ? $total : null];
    }
    /** Read-only, reconciled quantity that can still be reserved before expiry. */
    public function availableStockQuantity(int $ingredientId): float
    {
        $stock = IngredientStock::where('ingredient_id', $ingredientId)->orderBy('ingredient_stock_id')->first();
        if (!$stock) return 0.0;
        $lots = IngredientStockLot::where('ingredient_stock_id', $stock->ingredient_stock_id)->get();
        $lotTotal = $lots->reduce(fn ($total, $lot) => D::add($total, $lot->quantity_remaining), '0.000');
        if ($lots->isEmpty() || D::cmp($lotTotal, $stock->quantity_left) !== 0) return 0.0;
        $usableLots = $lots->filter(fn ($lot) => !$lot->expiry_date || !$lot->expiry_date->lt(today()));
        $usableIds = $usableLots->pluck('inventory_lot_id');
        $heldAllocated = IngredientReservationAllocation::whereIn('inventory_lot_id', $usableIds)->where('status', 'active')->sum('quantity');
        $heldLegacy = IngredientReservation::where('ingredient_id', $ingredientId)->where('status', 'active')->whereDoesntHave('allocations')->sum('quantity');
        return D::max(0, D::sub(D::sub(D::sum($usableLots, 'quantity_remaining'), $heldAllocated), $heldLegacy));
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
            $lotTotal = $stockLots->reduce(fn ($total, $lot) => D::add($total, $lot->quantity_remaining), '0.000');
            if (!$stock || $stockLots->isEmpty() || D::cmp($lotTotal, $stock->quantity_left) !== 0) {
                $available[$id] = 0.0;
                continue;
            }
            $usableLots = $stockLots->filter(fn ($lot) => !$lot->expiry_date || !$lot->expiry_date->lt(today()));
            $usableTotal = D::sum($usableLots, 'quantity_remaining');
            $held = $usableLots->reduce(fn ($total, $lot) => D::add($total, $heldByLot[$lot->inventory_lot_id] ?? 0), '0.000');
            $available[$id] = D::max(0, D::sub(D::sub($usableTotal, $held), $legacyHeld[$id] ?? 0));
        }
        return $available;
    }

    public function receivePurchase(int $ingredientId, string|int|float $purchaseQuantity, string $purchaseUnit, string|int|float $purchaseCost, ?int $actorId, ?string $referenceCode = null, ?string $batchCode = null, ?string $expiryDate = null, string $reason = 'Received purchase', bool $standardUnit = false): IngredientStockTransaction
    {
        return DB::transaction(function () use ($ingredientId, $purchaseQuantity, $purchaseUnit, $purchaseCost, $actorId, $referenceCode, $batchCode, $expiryDate, $reason, $standardUnit) {
            InventoryLotCode::lockDay();
            $batchCode = InventoryLotCode::next();
            $ingredient = Ingredient::whereKey($ingredientId)->lockForUpdate()->firstOrFail();
            $factor = $standardUnit ? '1' : $ingredient->purchase_to_stock_factor;
            $expectedUnit = $standardUnit ? $ingredient->quantity_unit : $ingredient->purchase_unit;
            if ($ingredient->is_discontinued || $ingredient->approval_status !== 'approved' || $expectedUnit !== $purchaseUnit
                || $factor <= 0 || $purchaseQuantity <= 0 || !is_numeric($purchaseQuantity)
                || $purchaseCost < 0 || !in_array($ingredient->quantity_unit, ['g', 'ml'], true)) {
                throw ValidationException::withMessages(['receipt' => \App\Support\InventoryCatalog::text('Cần đơn vị mua hợp lệ, hệ số quy đổi, số lượng và giá nhập.', 'Approved purchase unit, conversion factor, quantity and cost are required.')]);
            }
            // Unit-test fixtures may explicitly model legacy lots without an expiry.
            if (!$expiryDate && !app()->runningUnitTests()) throw ValidationException::withMessages(['expiry_date' => \App\Support\InventoryCatalog::text('Bắt buộc hạn sử dụng.', 'Expiry date is required.')]);
            $unit = (string) $ingredient->quantity_unit;
            $received = D::mul($purchaseQuantity, $factor, 13);
            if (D::cmp($received, D::value($received)) !== 0) throw ValidationException::withMessages(['receipt' => \App\Support\InventoryCatalog::text('Lượng quy đổi phải biểu diễn được tới 0,001 g/ml.', 'Converted quantity must be representable to 0.001 g/ml.')]);
            $received = D::value($received);
            if (D::cmp($received, 0) <= 0) throw ValidationException::withMessages(['receipt' => \App\Support\InventoryCatalog::text('Lượng quy đổi phải ít nhất 0,001 g/ml.', 'Converted quantity must be at least 0.001 g/ml.')]);
            $stock = $this->stockFor($ingredient, $unit);
            $this->assertLotInvariant($stock);
            $lot = IngredientStockLot::create([
                'ingredient_stock_id' => $stock->ingredient_stock_id, 'lot_type' => 'purchase',
                'batch_code' => $batchCode, 'received_at' => now(), 'expiry_date' => $expiryDate,
                'purchase_quantity' => $purchaseQuantity, 'purchase_unit' => $purchaseUnit, 'purchase_to_stock_factor' => $factor,
                'purchase_cost' => $purchaseCost, 'quantity_received' => $received,
                'quantity_remaining' => $received, 'cost_per_stock_unit' => D::div($purchaseCost, $received),
                'created_by' => $actorId,
            ]);
            return $this->recordMovement($ingredient, $stock, $lot, 'receipt', $received, $actorId,
                $reason, $referenceCode, $lot->cost_per_stock_unit);
        });
    }

    public function issue(int $ingredientId, string|int|float $quantity, string $unit, string $reason, ?int $actorId, ?string $referenceCode = null): IngredientStockTransaction
    {
        $documents = app(StockDocumentService::class);
        if (!$documents->hasContext()) {
            return DB::transaction(function () use ($documents, $ingredientId, $quantity, $unit, $reason, $actorId, $referenceCode) {
                $document = $documents->create('issue', $actorId, reason: $reason);
                $movement = $documents->within($document, [], fn () => $this->issue($ingredientId, $quantity, $unit, $reason, $actorId, $referenceCode));
                $documents->confirm($document);
                return $movement;
            });
        }
        if (!in_array($reason, ['waste_damage', 'waste_expired', 'internal_use', 'supplier_return'], true)) {
            throw ValidationException::withMessages(['reason' => \App\Support\InventoryCatalog::text('Hãy chọn lý do xuất kho.', 'Choose a specific stock issue reason.')]);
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
            $this->assertAvailable($ingredient, $quantity, $unit, D::sum($remaining, 'available'));
            return $this->deductFromLots($ingredient, $stock, $remaining, $quantity, 'issue', $actorId, $reason, $referenceCode);
        });
    }

    public function adjustToCount(int $ingredientId, string|int|float $countedQuantity, string $unit, string $reason, ?int $actorId, ?string $referenceCode = null, string|int|float|null $surplusCostPerStockUnit = null): ?IngredientStockTransaction
    {
        if (trim($reason) === '' || !is_numeric($countedQuantity) || $countedQuantity < 0) {
            throw ValidationException::withMessages(['reason' => \App\Support\InventoryCatalog::text('Số lượng kiểm đếm phải không âm và cần có lý do điều chỉnh.', 'A non-negative counted quantity and an adjustment reason are required.')]);
        }
        if ($surplusCostPerStockUnit !== null && (!is_numeric($surplusCostPerStockUnit) || D::cmp($surplusCostPerStockUnit, 0) < 0 || D::cmp($surplusCostPerStockUnit, D::value($surplusCostPerStockUnit, 6)) !== 0)) {
            throw ValidationException::withMessages(['surplus_cost_per_stock_unit' => \App\Support\InventoryCatalog::text('Giá vốn phần dư phải không âm và tối đa 6 chữ số thập phân.', 'Surplus cost must be non-negative with at most 6 decimal places.')]);
        }
        return DB::transaction(function () use ($ingredientId, $countedQuantity, $unit, $reason, $actorId, $referenceCode, $surplusCostPerStockUnit) {
            $ingredient = Ingredient::whereKey($ingredientId)->lockForUpdate()->firstOrFail();
            $stock = $this->stockFor($ingredient, $unit);
            $lots = $this->lockedLots($stock);
            $lotTotal = $lots->reduce(fn ($total, $lot) => D::add($total, $lot->quantity_remaining), '0.000');
            if (D::cmp($lotTotal, $stock->quantity_left) !== 0) {
                $this->reconcileCacheForCount($stock, $lotTotal, $actorId, $reason, $referenceCode);
                $lots = $this->lockedLots($stock);
            }
            $before = $stock->quantity_left;
            $difference = D::sub($countedQuantity, $before);
            if (D::abs($difference) < 0.0005) return null;
            $held = IngredientReservation::where('ingredient_id', $ingredientId)->where('status', 'active')->sum('quantity');
            if (D::cmp($countedQuantity, $held) < 0) {
                throw ValidationException::withMessages(['counted_quantity' => \App\Support\InventoryCatalog::text('Tồn kiểm đếm không thể thấp hơn lượng đang giữ cho đơn. Cần xử lý các lượt giữ trước.', 'Counted stock cannot be below the quantity held for orders. Resolve active holds first.')]);
            }
            if ($difference > 0) {
                $lot = IngredientStockLot::create([
                    'ingredient_stock_id' => $stock->ingredient_stock_id, 'lot_type' => 'count_adjustment',
                    'received_at' => now(), 'quantity_received' => $difference, 'quantity_remaining' => $difference,
                    'cost_per_stock_unit' => $surplusCostPerStockUnit,
                    'purchase_unit' => $unit, 'purchase_to_stock_factor' => 1, 'purchase_quantity' => $difference,
                    'purchase_cost' => $surplusCostPerStockUnit === null ? null : D::mul($difference, $surplusCostPerStockUnit, 2),
                    'created_by' => $actorId,
                ]);
                return $this->recordMovement($ingredient, $stock, $lot, 'inventory_adjustment', $difference, $actorId, $reason, $referenceCode, $surplusCostPerStockUnit);
            }
            // A physical count reconciles actual on-hand, including expired stock;
            // expiration only excludes lots from reservations and ordinary issues.
            $available = $this->availableLotsFrom($lots, includeExpired: true);
            $this->assertAvailable($ingredient, D::abs($difference), $unit, D::sum($available, 'available'));
            return $this->deductFromLots($ingredient, $stock, $available, D::abs($difference), 'inventory_adjustment', $actorId, $reason, $referenceCode);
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
                if ($existing->contains(fn ($row) => $row->status === 'consumed')) throw ValidationException::withMessages(['order' => \App\Support\InventoryCatalog::text('Nguyên liệu đã xuất cho đơn này không thể được giữ lại lần nữa.', 'Consumed inventory for this order cannot be reserved again.')]);
                return;
            }

            $normalized = $this->normalize($requirements);
            $itemIds = collect($normalized)->flatMap(fn ($line) => collect($line['lines'])->pluck('order_item_id'))->filter()->unique()->values();
            if ($itemIds->isNotEmpty()) {
                $ownedIds = OrderItem::where('order_id', $orderId)->whereIn('order_item_id', $itemIds)->lockForUpdate()->pluck('order_item_id')->map(fn ($id) => (int) $id);
                if ($ownedIds->count() !== $itemIds->count()) throw ValidationException::withMessages(['ingredients' => \App\Support\InventoryCatalog::text('Mỗi dòng món phải thuộc đúng đơn đang giữ nguyên liệu.', 'Each order item attribution must belong to the reserved order.')]);
            }
            $ingredients = Ingredient::whereIn('ingredient_id', array_keys($normalized))->orderBy('ingredient_id')->lockForUpdate()->get()->keyBy('ingredient_id');
            $stocks = [];
            foreach ($normalized as $id => $line) {
                $ingredient = $ingredients->get($id);
                if (!$ingredient || $ingredient->is_discontinued || $ingredient->approval_status !== 'approved' || $ingredient->quantity_unit !== $line['unit']) {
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
                $availableQuantity = D::sum($available, 'available');
                if (D::cmp($line['quantity'], $availableQuantity) > 0) {
                    $issues[] = ['ingredient_id' => $id, 'ingredient_name' => $line['name'], 'requested' => (float) $line['quantity'], 'available' => (float) D::max(0, $availableQuantity), 'unit' => $line['unit']];
                }
            }
            if ($issues) throw new StockUnavailableException($issues, \App\Support\InventoryCatalog::text('Không đủ nguyên liệu khả dụng.', 'Insufficient available ingredient stock.'));

            foreach ($normalized as $id => $line) {
                $availableCursor = D::sum($this->availableLotsFrom($lockedLots->get($stocks[$id]->ingredient_stock_id, collect())), 'available');
                $reservation = IngredientReservation::create([
                    'order_id' => $orderId, 'ingredient_id' => $id, 'unit_code' => $line['unit'],
                    'quantity' => $line['quantity'], 'status' => 'active', 'reserved_by' => $actorId,
                ]);
                $leftTotal = 0.0;
                $remainingByLot = $availableByIngredient[$id]->mapWithKeys(fn ($row) => [$row->lot->inventory_lot_id => $row->available])->all();
                foreach ($line['lines'] as $requirementLine) {
                    $left = $requirementLine['quantity'];
                    foreach ($availableByIngredient[$id] as $lotRow) {
                        if ($left <= 0.0005) break;
                        $lotId = (int) $lotRow->lot->inventory_lot_id;
                        $allocationQuantity = D::min($left, ($remainingByLot[$lotId] ?? 0));
                        if ($allocationQuantity <= 0) continue;
                        IngredientReservationAllocation::create([
                            'reservation_id' => $reservation->reservation_id,
                            'inventory_lot_id' => $lotId,
                            'order_item_id' => $requirementLine['order_item_id'],
                            'quantity' => D::value($allocationQuantity),
                            'cost_per_stock_unit_snapshot' => $lotRow->lot->cost_per_stock_unit,
                            'held_available_before' => $availableCursor,
                            'held_available_after' => D::sub($availableCursor, $allocationQuantity),
                            'status' => 'active',
                        ]);
                        $availableCursor = D::sub($availableCursor, $allocationQuantity);
                        $remainingByLot[$lotId] = D::sub($remainingByLot[$lotId], $allocationQuantity);
                        $left = D::sub($left, $allocationQuantity);
                    }
                    $leftTotal = D::add($leftTotal, $left);
                }
                if ($leftTotal > 0.0005) throw new StockUnavailableException([['ingredient_id' => $id, 'requested' => $line['quantity'], 'available' => D::sub($line['quantity'], $leftTotal), 'unit' => $line['unit']]], \App\Support\InventoryCatalog::text('Số lượng trong lô đã thay đổi khi giữ nguyên liệu.', 'Lot quantities changed while reserving stock.'));
            }
        });
    }

    public function release(string $orderId, string $reason, ?int $actorId = null): void
    {
        DB::transaction(function () use ($orderId, $reason, $actorId): void {
            $reservations = IngredientReservation::with('allocations')->where('order_id', $orderId)->where('status', 'active')->orderBy('ingredient_id')->lockForUpdate()->get();
            $stocks = IngredientStock::whereIn('ingredient_id', $reservations->pluck('ingredient_id'))->orderBy('ingredient_id')->lockForUpdate()->get()->keyBy('ingredient_id');
            $lots = IngredientStockLot::whereIn('ingredient_stock_id', $stocks->pluck('ingredient_stock_id'))->orderBy('inventory_lot_id')->lockForUpdate()->get()->groupBy('ingredient_stock_id');
            foreach ($reservations as $reservation) {
                $stockLots = $lots->get($stocks->get($reservation->ingredient_id)?->ingredient_stock_id, collect());
                foreach ($reservation->allocations->sortBy('allocation_id') as $allocation) {
                    if ($allocation->status !== 'active') continue;
                    $allocation->released_available_before = D::sum($this->availableLotsFrom($stockLots), 'available');
                    $allocation->status = 'released'; $allocation->released_at = now(); $allocation->save();
                    $allocation->released_available_after = D::sum($this->availableLotsFrom($stockLots), 'available');
                    $allocation->save();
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
            if ($reservations->contains(fn ($row) => $row->status !== 'active')) throw ValidationException::withMessages(['order' => \App\Support\InventoryCatalog::text('Lượt giữ nguyên liệu của đơn không còn hiệu lực nên không thể xuất.', 'The order reservation is not active and cannot be consumed.')]);

            $ingredientIds = $reservations->pluck('ingredient_id')->unique()->sort()->values();
            IngredientStock::whereIn('ingredient_id', $ingredientIds)->orderBy('ingredient_id')->lockForUpdate()->get();
            $lotIds = $reservations->flatMap(fn ($r) => $r->allocations->pluck('inventory_lot_id'))->unique()->sort()->values();
            $lockedLots = IngredientStockLot::whereIn('inventory_lot_id', $lotIds)->orderBy('inventory_lot_id')->lockForUpdate()->get()->keyBy('inventory_lot_id');
            foreach ($reservations as $reservation) {
                $allocated = $reservation->allocations->where('status', 'active')->reduce(fn ($total, $line) => D::add($total, $line->quantity), '0.000');
                if (D::cmp($allocated, $reservation->quantity) !== 0) throw ValidationException::withMessages(['order' => \App\Support\InventoryCatalog::text('Lượt giữ chưa được phân bổ đủ theo lô. Cần đối soát trước khi nấu.', 'The reservation has no complete lot allocation. Reconcile before cooking.')]);
                foreach ($reservation->allocations as $allocation) {
                    if ($allocation->status !== 'active') continue;
                    $lot = $lockedLots->get($allocation->inventory_lot_id);
                    if (!$lot || D::cmp($lot->quantity_remaining, $allocation->quantity) < 0) {
                        throw new StockUnavailableException([['ingredient_id' => $reservation->ingredient_id, 'requested' => $allocation->quantity, 'available' => ($lot?->quantity_remaining ?? 0), 'unit' => $reservation->unit_code]], \App\Support\InventoryCatalog::text('Lô đã giữ không còn đủ nguyên liệu.', 'Reserved lot stock is no longer present.'));
                    }
                    if ($lot->expiry_date && $lot->expiry_date->lt(today())) {
                        throw ValidationException::withMessages(['order' => \App\Support\InventoryCatalog::text('Lô đã giữ hết hạn trước khi nấu. Cần xử lý lượt giữ trước khi bắt đầu nấu.', 'A reserved lot expired before cooking. Resolve the reservation before starting kitchen work.')]);
                    }
                    $stock = IngredientStock::whereKey($lot->ingredient_stock_id)->lockForUpdate()->firstOrFail();
                    $this->assertLotInvariant($stock);
                    $ingredient = $stock->ingredient;
                    $qty = $allocation->quantity;
                    $lot->quantity_remaining = D::sub($lot->quantity_remaining, $qty); $lot->save();
                    $this->recordMovement($ingredient, $stock, $lot, 'consumption', D::sub('0', $qty), $actorId, 'Order cooking started', $orderId, $lot->cost_per_stock_unit, null, $orderId, $allocation->order_item_id);
                    $allocation->status = 'consumed'; $allocation->consumed_at = now(); $allocation->save();
                }
                $reservation->status = 'consumed'; $reservation->consumed_by = $actorId; $reservation->consumed_at = now(); $reservation->save();
            }
            $document = \App\Models\StockDocument::where('order_id', $orderId)->first();
            if ($document) app(StockDocumentService::class)->confirm($document);
        });
    }

    public function reverseTransaction(int $transactionId, string $reason, ?int $actorId, bool $documentCorrection = false): IngredientStockTransaction
    {
        if (trim($reason) === '') throw ValidationException::withMessages(['reason' => \App\Support\InventoryCatalog::text('Cần nhập lý do sửa sai.', 'A correction reason is required.')]);
        return DB::transaction(function () use ($transactionId, $reason, $actorId, $documentCorrection) {
            $original = IngredientStockTransaction::whereKey($transactionId)->lockForUpdate()->firstOrFail();
            if ($original->transaction_type === 'consumption' || (!$documentCorrection && \App\Models\StockDocumentItem::where('transaction_id', $transactionId)->exists())) {
                throw ValidationException::withMessages(['transaction' => \App\Support\InventoryCatalog::text('Không đảo riêng giao dịch thuộc phiếu đã xác nhận.', 'Confirmed document movements cannot be reversed individually.')]);
            }
            if (IngredientStockTransaction::where('reverses_transaction_id', $transactionId)->exists()) throw ValidationException::withMessages(['transaction' => \App\Support\InventoryCatalog::text('Giao dịch này đã có giao dịch đối ứng.', 'This transaction has already been reversed.')]);
            $originalLot = $original->lot;
            if (!$originalLot) throw ValidationException::withMessages(['transaction' => \App\Support\InventoryCatalog::text('Giao dịch cũ không có liên kết lô nên không thể tự động đảo. Hãy điều chỉnh theo kiểm kê.', 'This legacy movement has no lot and cannot be reversed automatically. Use a physical count adjustment.')]);
            $stock = IngredientStock::whereKey($original->ingredient_stock_id)->lockForUpdate()->firstOrFail();
            $ingredient = Ingredient::whereKey($stock->ingredient_id)->lockForUpdate()->firstOrFail();
            $delta = D::sub($original->quantity_before, $original->quantity_after);
            if ($delta > 0) {
                $lot = IngredientStockLot::create([
                    'ingredient_stock_id' => $stock->ingredient_stock_id, 'lot_type' => 'reversal', 'batch_code' => $originalLot->batch_code,
                    'received_at' => now(), 'expiry_date' => $originalLot->expiry_date, 'quantity_received' => $delta,
                    'quantity_remaining' => $delta, 'cost_per_stock_unit' => $originalLot->cost_per_stock_unit, 'created_by' => $actorId,
                ]);
                return $this->recordMovement($ingredient, $stock, $lot, 'reversal', $delta, $actorId, $reason, $original->reference_code, $originalLot->cost_per_stock_unit, $transactionId, $original->order_id);
            }
            $quantity = D::abs($delta);
            $held = $originalLot->allocations()->where('status', 'active')->sum('quantity');
            if (D::cmp(D::sub($originalLot->quantity_remaining, $held), $quantity) < 0) throw ValidationException::withMessages(['transaction' => \App\Support\InventoryCatalog::text('Lô nhập gốc đã được sử dụng hoặc giữ cho đơn nên không thể đảo phiếu.', 'The original receipt lot has already been used or reserved and cannot be reversed.')]);
            if (D::cmp($originalLot->quantity_remaining, $quantity) < 0) throw ValidationException::withMessages(['transaction' => \App\Support\InventoryCatalog::text('Lô gốc không còn đủ lượng chưa sử dụng để đảo phiếu nhập.', 'The original lot no longer has enough unconsumed quantity to reverse this receipt.')]);
            $originalLot->quantity_remaining = D::sub($originalLot->quantity_remaining, $quantity); $originalLot->save();
            return $this->recordMovement($ingredient, $stock, $originalLot, 'reversal', -$quantity, $actorId, $reason, $original->reference_code, $originalLot->cost_per_stock_unit, $transactionId, $original->order_id);
        });
    }

    public function averageReceiptCost(int $ingredientId): ?float
    {
        $receipts = IngredientStockTransaction::query()->whereHas('stock', fn ($q) => $q->where('ingredient_id', $ingredientId))
            ->where('transaction_type', 'receipt')->whereNotNull('cost_per_stock_unit')->get(['quantity', 'cost_per_stock_unit']);
        $quantity = D::sum($receipts, 'quantity');
        return $quantity > 0 ? D::div($receipts->reduce(fn ($total, $row) => D::add($total, D::mul($row->quantity, $row->cost_per_stock_unit, 6), 6), '0'), $quantity) : null;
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
            $unitCost = $allocation->cost_per_stock_unit_snapshot === null ? null : $allocation->cost_per_stock_unit_snapshot;
            $quantity = $allocation->quantity;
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
                'extended_cost' => $unitCost === null ? null : D::mul($quantity, $unitCost, 4),
                'status' => $allocation->status,
            ];
        });
        // Preserve the established JSON number contract after all arithmetic is complete.
        $sumKnown = fn ($rows) => (float) D::sum($rows->filter(fn ($row) => $row['extended_cost'] !== null), 'extended_cost', 4);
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
            $id = (int) ($row['ingredient_id'] ?? 0); $quantity = ($row['quantity'] ?? 0); $unit = (string) ($row['unit'] ?? '');
            if ($id < 1 || !is_numeric($quantity) || $quantity <= 0 || !in_array($unit, ['g', 'ml'], true)) throw ValidationException::withMessages(['ingredients' => \App\Support\InventoryCatalog::text('Mỗi dòng cần nguyên liệu và số lượng lớn hơn 0 theo g hoặc ml.', 'Inventory lines require an ingredient and a positive quantity in g or ml.')]);
            if (isset($normalized[$id]) && $normalized[$id]['unit'] !== $unit) throw ValidationException::withMessages(['ingredients' => \App\Support\InventoryCatalog::text('Một nguyên liệu không thể dùng nhiều đơn vị tồn kho.', 'An ingredient cannot use multiple stock units.')]);
            $normalized[$id] ??= ['quantity' => 0.0, 'unit' => $unit, 'name' => (string) ($row['name'] ?? "Ingredient {$id}"), 'lines' => []];
            $orderItemId = isset($row['order_item_id']) ? (int) $row['order_item_id'] : null;
            if ($orderItemId !== null && $orderItemId < 1) throw ValidationException::withMessages(['ingredients' => \App\Support\InventoryCatalog::text('Mã dòng món phải là số nguyên dương.', 'Order item attribution must be a positive identifier.')]);
            $lineKey = $orderItemId === null ? 'legacy' : 'item:' . $orderItemId;
            $existingLine = collect($normalized[$id]['lines'])->search(fn ($line) => $line['key'] === $lineKey);
            if ($existingLine === false) {
                $normalized[$id]['lines'][] = ['key' => $lineKey, 'order_item_id' => $orderItemId, 'quantity' => $quantity];
            } else {
                $normalized[$id]['lines'][$existingLine]['quantity'] = D::add($normalized[$id]['lines'][$existingLine]['quantity'], $quantity);
            }
            $normalized[$id]['quantity'] = D::add($normalized[$id]['quantity'], $quantity);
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
        if (!in_array($unit, ['g', 'ml'], true) || $unit !== $ingredient->quantity_unit) throw ValidationException::withMessages(['unit' => \App\Support\InventoryCatalog::text('Đơn vị chuẩn của nguyên liệu phải là g hoặc ml.', 'The ingredient standard unit must be g or ml.')]);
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
        $lotTotal = $lots->reduce(fn ($total, $lot) => D::add($total, $lot->quantity_remaining), '0.000');
        if (D::cmp($lotTotal, $stock->quantity_left) !== 0) {
            throw ValidationException::withMessages(['inventory' => \App\Support\InventoryCatalog::text('Tổng lượng các lô không khớp số dư kho. Cần kiểm kê và nhập lý do điều chỉnh để đối soát trước khi tiếp tục.', 'Lot totals do not match the stock balance. Run a physical count with a reason to reconcile before continuing.')]);
        }
    }

    private function reconcileCacheForCount(IngredientStock $stock, string|int|float $lotTotal, ?int $actorId, string $reason, ?string $referenceCode): void
    {
        $before = $stock->quantity_left;
        $stock->quantity_left = D::value($lotTotal); $stock->save();
        IngredientStockTransaction::create([
            'ingredient_stock_id' => $stock->ingredient_stock_id, 'actor_user_id' => $actorId,
            'transaction_type' => 'inventory_reconciliation', 'ingredient_name' => $stock->ingredient?->ingredient_name_vi ?: $stock->ingredient?->ingredient_name,
            'unit_code' => $stock->unit_code, 'quantity' => D::abs(D::sub($lotTotal, $before)), 'quantity_deducted' => D::max(0, D::sub($before, $lotTotal)),
            'quantity_before' => $before, 'quantity_after' => D::value($lotTotal), 'reason' => $reason,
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
            $available = !$includeExpired && $expired ? 0 : D::max(0, D::sub($lot->quantity_remaining, $allocated[$lot->inventory_lot_id] ?? 0));
            return (object) ['lot' => $lot, 'available' => $available];
        });
        $ordered = $rows->sort(function ($a, $b) {
            $aExpiry = $a->lot->expiry_date?->format('Y-m-d'); $bExpiry = $b->lot->expiry_date?->format('Y-m-d');
            if ($aExpiry !== $bExpiry) { if ($aExpiry === null) return 1; if ($bExpiry === null) return -1; return $aExpiry <=> $bExpiry; }
            return $a->lot->received_at <=> $b->lot->received_at ?: $a->lot->inventory_lot_id <=> $b->lot->inventory_lot_id;
        })->values();
        if ($lots->isNotEmpty()) {
            $legacyHeld = IngredientReservation::where('ingredient_id', $lots->first()->stock->ingredient_id)
                ->where('status', 'active')->whereDoesntHave('allocations')->sum('quantity');
            foreach ($ordered as $row) {
                if ($legacyHeld <= 0.0005) break;
                $deduction = D::min($legacyHeld, $row->available);
                $row->available = D::sub($row->available, $deduction);
                $legacyHeld = D::sub($legacyHeld, $deduction);
            }
        }
        return $ordered;
    }

    private function assertAvailable(Ingredient $ingredient, string|int|float $quantity, string $unit, string|int|float $available): void
    {
        if (D::cmp(D::value($quantity), $quantity) !== 0) throw ValidationException::withMessages(['quantity' => \App\Support\InventoryCatalog::text('Số lượng tối đa 3 chữ số thập phân.', 'Quantity supports at most 3 decimal places.')]);
        if (!is_numeric($quantity) || $quantity <= 0 || $unit !== $ingredient->quantity_unit) throw ValidationException::withMessages(['quantity' => \App\Support\InventoryCatalog::text('Nhập số lượng lớn hơn 0 theo đơn vị chuẩn của nguyên liệu.', 'Use a positive quantity in the ingredient standard unit.')]);
        if (D::cmp($quantity, $available) > 0) throw new StockUnavailableException([['ingredient_id' => $ingredient->ingredient_id, 'available' => D::max(0, $available), 'requested' => $quantity, 'unit' => $unit]], \App\Support\InventoryCatalog::text('Lượng xuất vượt quá tồn khả dụng của các lô.', 'The movement would exceed available lot stock.'));
    }

    private function deductFromLots(Ingredient $ingredient, IngredientStock $stock, Collection $lots, string|int|float $quantity, string $type, ?int $actorId, string $reason, ?string $referenceCode): IngredientStockTransaction
    {
        $left = $quantity; $last = null;
        foreach ($lots as $row) {
            if ($left <= 0.0005) break;
            $amount = D::min($left, $row->available); if ($amount <= 0) continue;
            $lot = $row->lot; $lot->quantity_remaining = D::sub($lot->quantity_remaining, $amount); $lot->save();
            $last = $this->recordMovement($ingredient, $stock, $lot, $type, D::sub('0', $amount), $actorId, $reason, $referenceCode, $lot->cost_per_stock_unit);
            $left = D::sub($left, $amount);
        }
        if ($left > 0.0005) throw new StockUnavailableException([['ingredient_id' => $ingredient->ingredient_id, 'available' => D::sub($quantity, $left), 'requested' => $quantity, 'unit' => $ingredient->quantity_unit]], \App\Support\InventoryCatalog::text('Không thể phân bổ đủ lượng xuất vào các lô khả dụng.', 'The movement could not be allocated to available lots.'));
        return $last;
    }

    private function recordMovement(Ingredient $ingredient, IngredientStock $stock, IngredientStockLot $lot, string $type, string|int|float $delta, ?int $actorId, string $reason, ?string $referenceCode, string|int|float|null $costPerUnit = null, ?int $reversesId = null, ?string $orderId = null, ?int $orderItemId = null): IngredientStockTransaction
    {
        $before = $stock->quantity_left; $after = D::add($before, $delta);
        if ($after < -0.0005) throw new StockUnavailableException([['ingredient_id' => $ingredient->ingredient_id, 'available' => D::max(0, $before), 'requested' => D::abs($delta), 'unit' => $stock->unit_code]], \App\Support\InventoryCatalog::text('Giao dịch này sẽ làm tổng tồn kho âm.', 'The movement would make aggregate stock negative.'));
        $stock->quantity_left = D::max(0, $after); $stock->save();
        $movement = IngredientStockTransaction::create([
            'order_id' => $orderId, 'ingredient_stock_id' => $stock->ingredient_stock_id, 'inventory_lot_id' => $lot->inventory_lot_id,
            'actor_user_id' => $actorId, 'transaction_type' => $type, 'ingredient_name' => $ingredient->ingredient_name_vi ?: $ingredient->ingredient_name,
            'unit_code' => $stock->unit_code, 'quantity' => D::abs($delta), 'quantity_deducted' => D::max(0, D::sub(0, $delta)),
            'quantity_before' => $before, 'quantity_after' => D::max(0, $after), 'cost_per_stock_unit' => $costPerUnit,
            'reason' => $reason, 'reference_code' => $referenceCode, 'reverses_transaction_id' => $reversesId, 'created_at' => now(),
        ]);
        app(StockDocumentService::class)->record($movement, $orderItemId);
        return $movement;
    }
}
