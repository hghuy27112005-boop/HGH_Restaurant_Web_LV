<?php

namespace App\Models;

use App\Services\InventoryLedgerService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Compatibility facade for inventory checks and order reservation transitions. */
class Stock extends Model
{
    public const ORDER_LIMIT = 50;
    public const IMMEDIATE_WINDOW_MINUTES = 10;

    public static function assertCartLineLimits(array $items): void
    {
        $lines = collect($items)->groupBy(fn (array $item) => implode(':', [
            (int) ($item['dish_id'] ?? 0), $item['price_tier'] ?? 'standard',
        ]));
        if ($lines->contains(fn ($line) => $line->sum(fn ($item) => (int) ($item['quantity'] ?? 0)) > self::ORDER_LIMIT)) {
            throw ValidationException::withMessages(['items' => request()->getPreferredLanguage(['vi', 'en']) === 'en'
                ? 'A cart line can contain up to 50 servings.' : 'Một dòng trong giỏ chỉ được tối đa 50 suất.']);
        }
    }

    public static function orderLimitIssues(array $items): array
    {
        self::buildRequirements($items);
        return [];
    }

    public static function planOrder($order): array
    {
        $now = now();
        $fallback = ['date' => $now->toDateString(), 'immediate' => true];
        if ($order->order_type === 'booking_table') {
            $booking = BookingTable::where('order_id', $order->order_id)->first();
            if (!$booking) return $fallback;
            $startsAt = $booking->startsAt();
            if (!$order->items()->exists()) return ['date' => $startsAt->toDateString(), 'immediate' => false];
            $cookAt = $booking->preparation_estimated_at
                ?? $startsAt->copy()->subMinutes(Delivery::preparationMinutesForOrder($order));
            return ['date' => $startsAt->toDateString(), 'immediate' => $cookAt->lte($now->copy()->addMinutes(self::IMMEDIATE_WINDOW_MINUTES))];
        }
        $delivery = Delivery::where('order_id', $order->order_id)->first();
        if (!$delivery) return $fallback;
        if (!$delivery->preferred_delivery_time) return $fallback;
        // `preparation_estimated_at` is the scheduled estimate; `cooking_at` is
        // a legacy fallback and must not be treated as the actual start time.
        $cookAt = $delivery->preparation_estimated_at ?? $delivery->cooking_at;
        if (!$cookAt) {
            $draft = $delivery->replicate();
            $draft->applyCookingSchedule($now);
            $cookAt = $draft->cooking_at;
        }
        return ['date' => $cookAt->toDateString(), 'immediate' => $cookAt->lte($now->copy()->addMinutes(self::IMMEDIATE_WINDOW_MINUTES))];
    }

    public static function checkOrder($order): ?array
    {
        $plan = self::planOrder($order);
        return self::checkAvailability(self::itemsFromOrder($order), $plan['date'], $plan['immediate']);
    }

    /** Read-only availability check; never creates stock or changes a balance. */
    public static function checkAvailability(array $items, string $date, bool $immediate): ?array
    {
        $requirements = self::buildRequirements($items);
        if (!$requirements) return null;
        $available = [];
        foreach ($requirements as $line) {
            $available[$line['ingredient_id']] = app(InventoryLedgerService::class)->availableStockQuantity((int) $line['ingredient_id']);
        }
        $issues = [];
        foreach ($requirements as $line) {
            $left = $available[$line['ingredient_id']];
            if ($left + 0.0005 < $line['quantity']) $issues[] = [
                'ingredient_id' => $line['ingredient_id'], 'ingredient_name' => $line['name'],
                'requested' => $line['quantity'], 'available' => $left, 'unit' => $line['unit'],
            ];
        }
        return $issues ? ['status' => 'insufficient', 'out_of_stock' => $issues] : null;
    }

    /** Deliberately not a payment hook: the order workflow owns payment timing. */
    public static function commitAtPayment($order): void
    {
        // Payment alone is not restaurant acceptance; the workflow calls reservation explicitly.
    }

    /** Reserve canonical ingredient quantities. $date remains for legacy caller compatibility. */
    public static function reserveForOrder($order, string $date, ?int $actorId = null): void
    {
        app(InventoryLedgerService::class)->reserve((string) $order->order_id, self::buildRequirements(self::itemsFromOrder($order), true), $actorId, $date);
    }

    public static function releaseReservationForOrder($order, string $reason, ?int $actorId = null): void
    {
        app(InventoryLedgerService::class)->release((string) $order->order_id, $reason, $actorId);
    }

    public static function consumeReservationForOrder($order, ?int $actorId = null): void
    {
        DB::transaction(function () use ($order, $actorId): void {
            $locked = Order::whereKey($order->order_id)->lockForUpdate()->firstOrFail();
            if ($locked->stock_deducted_at !== null) return;
            if (!IngredientReservation::where('order_id', $order->order_id)->whereIn('status', ['active', 'consumed'])->exists()) {
                throw ValidationException::withMessages(['order' => 'No active inventory reservation exists for this order.']);
            }
            app(InventoryLedgerService::class)->consume((string) $order->order_id, $actorId);
            Order::whereKey($order->order_id)->update(['stock_deducted_at' => now()]);
        });
    }

    public static function consumeForOrder($order, string $date, ?int $actorId = null): void
    {
        self::consumeReservationForOrder($order, $actorId);
    }

    /** Legacy cancellation adapter: release only unconsumed reservations; consumed stock is never restored. */
    public static function restoreForOrder($order, ?string $reason = null, ?int $actorId = null): void
    {
        if ($order->stock_deducted_at !== null || IngredientReservation::where('order_id', $order->order_id)->where('status', 'consumed')->exists()) return;
        self::releaseReservationForOrder($order, $reason ?: 'order_cancelled_before_cooking', $actorId);
    }

    /** Time-based workflow transitions are intentionally disabled. */
    public static function deductDueBookings(): void
    {
        // Compatibility no-op: kitchen actions must be explicit workflow events.
    }

    public static function shortagePayload(array $result): array
    {
        $english = \App\Support\PreferredLanguage::fromRequest(request()) === 'en';
        $issues = collect($result['out_of_stock'] ?? [])->map(function (array $issue) use ($english): array {
            $ingredient = !empty($issue['ingredient_id']) ? Ingredient::find($issue['ingredient_id']) : null;
            return array_merge($issue, [
                'ingredient_name' => $english
                    ? ($ingredient?->ingredient_name ?: $issue['ingredient_name'])
                    : ($ingredient?->ingredient_name_vi ?: $issue['ingredient_name']),
            ]);
        })->all();
        return [
            'message' => $english ? 'Some ingredients do not have enough available stock.' : 'Một số nguyên liệu không đủ tồn khả dụng.',
            'stock_status' => $result['status'] ?? 'insufficient',
            'needs_stock' => [],
            'out_of_stock' => $issues,
        ];
    }

    private static function buildRequirements(array $items, bool $attributeOrderItems = false): array
    {
        $requirements = [];
        $dishes = Dish::whereIn('dish_id', collect($items)->pluck('dish_id')->filter()->unique())->get()->keyBy('dish_id');
        foreach ($items as $item) {
            $itemQty = (int) ($item['quantity'] ?? 1);
            if ($itemQty < 1) throw ValidationException::withMessages(['items' => 'Order item quantity must be positive.']);
            $snapshot = $item['ingredient_quantities_snapshot'] ?? $item['ingredient_quantities'] ?? null;
            if (is_string($snapshot)) $snapshot = json_decode($snapshot, true);
            if (!is_array($snapshot) || !$snapshot) {
                $dish = $dishes->get($item['dish_id'] ?? null);
                $snapshot = $dish?->recipeMeasurements()->with('ingredient')->get()->map(fn ($measurement) => [
                    'ingredient_id' => $measurement->ingredient_id,
                    'name' => $measurement->ingredient?->ingredient_name_vi ?: $measurement->ingredient?->ingredient_name,
                    'unit' => $measurement->quantity_unit,
                    'quantity' => $measurement->quantity_standard,
                ])->all() ?? [];
            }
            if (!$snapshot) throw ValidationException::withMessages(['ingredients' => 'A measured recipe in g/ml is required before inventory can be checked.']);
            foreach ($snapshot as $line) {
                $id = (int) ($line['ingredient_id'] ?? 0);
                $quantity = (string) ($line['quantity'] ?? 0);
                $unit = (string) ($line['unit'] ?? '');
                if ($id < 1 || !is_numeric($quantity) || $quantity <= 0 || !in_array($unit, ['g', 'ml'], true)) {
                    throw ValidationException::withMessages(['ingredients' => 'Recipe inventory quantities must be positive and measured in g or ml.']);
                }
                $ingredient = Ingredient::whereKey($id)->first();
                if (!$ingredient || $ingredient->is_discontinued || $ingredient->approval_status !== 'approved' || $ingredient->quantity_unit !== $unit) {
                    throw ValidationException::withMessages(['ingredients' => 'Recipe ingredient must be approved in the catalog and match its standard unit.']);
                }
                $orderItemId = $attributeOrderItems ? (int) ($item['order_item_id'] ?? 0) : 0;
                if ($attributeOrderItems && $orderItemId < 1) {
                    throw ValidationException::withMessages(['ingredients' => 'Order item attribution is required when reserving an order.']);
                }
                $key = $attributeOrderItems ? $id . ':' . $orderItemId : (string) $id;
                $requirements[$key] ??= [
                    'ingredient_id' => $id, 'name' => $ingredient->ingredient_name_vi ?: $ingredient->ingredient_name,
                    'quantity' => 0.0, 'unit' => $unit,
                    ...($attributeOrderItems ? ['order_item_id' => $orderItemId] : []),
                ];
                if ($requirements[$key]['unit'] !== $unit) throw ValidationException::withMessages(['ingredients' => 'An ingredient cannot use multiple stock units.']);
                $requirements[$key]['quantity'] = \App\Support\StockDecimal::add($requirements[$key]['quantity'], \App\Support\StockDecimal::mul($quantity, $itemQty));
            }
        }
        uasort($requirements, fn (array $a, array $b) => [$a['ingredient_id'], $a['order_item_id'] ?? 0] <=> [$b['ingredient_id'], $b['order_item_id'] ?? 0]);
        foreach ($requirements as &$line) $line['quantity'] = \App\Support\StockDecimal::value($line['quantity']);
        return array_values($requirements);
    }

    private static function itemsFromOrder($order): array
    {
        $order->loadMissing('items');
        return $order->items->map(fn ($item) => [
            'order_item_id' => (int) $item->order_item_id,
            'dish_id' => $item->dish_id, 'quantity' => (int) $item->quantity,
            'ingredient_quantities_snapshot' => $item->ingredient_quantities_snapshot,
        ])->all();
    }
}
