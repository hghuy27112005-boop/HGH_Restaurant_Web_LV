<?php

namespace App\Http\Controllers;

use App\Exceptions\StockUnavailableException;
use App\Models\BookingTable;
use App\Models\Delivery;
use App\Models\KitchenOrderRun;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderWorkflowEvent;
use App\Models\Stock;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\PreferredLanguage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KitchenOrderController extends Controller
{
    public function adminQueue(Request $request)
    {
        if (!$request->user()->hasOrderTaskPermission('dispatch')) abort(403);

        $orders = $this->eligibleOrders()
            ->sort(fn (Order $left, Order $right) => $this->comparePriority($left, $right))
            ->values();

        $shortages = KitchenOrderRun::where('status', 'returned_to_admin')
            ->with(['order.bill', 'order.user'])
            ->get()
            ->map(fn (KitchenOrderRun $run) => [
                'order_id' => $run->order_id,
                'bill_id' => $run->order?->bill?->bill_id,
                'username' => $run->order?->user?->username,
                'stock_issue' => $run->stock_issue ?? [],
            ])
            ->values();

        return response()->json([
            'data' => $orders->map(fn (Order $order) => $this->formatOrder($order))->values(),
            'shortages' => $shortages,
        ]);
    }

    public function dispatchAll(Request $request)
    {
        if (!$request->user()->hasOrderTaskPermission('dispatch')) abort(403);
        $actorId = (int) $request->user()->user_id;
        $orders = $this->eligibleOrders()
            ->sort(fn (Order $left, Order $right) => $this->comparePriority($left, $right))
            ->values();

        $sent = [];
        foreach ($orders as $candidate) {
            $dispatched = DB::transaction(function () use ($candidate, $actorId) {
                $order = Order::with(['bill', 'bookings', 'delivery', 'items'])
                    ->whereKey($candidate->order_id)->lockForUpdate()->first();
                if (!$order || !$this->isEligible($order)) return false;

                $run = KitchenOrderRun::whereKey($order->order_id)->lockForUpdate()->first();
                if ($run && !in_array($run->status, ['returned_to_admin', 'cancelled'], true)) return false;
                if ($order->stock_deducted_at !== null || $order->items->contains(fn ($item) => $item->prepared_quantity > 0)) return false;

                $run ??= new KitchenOrderRun(['order_id' => $order->order_id]);
                $run->status = 'queued';
                $run->demand_at = $this->demandAt($order);
                $run->dispatched_at = now();
                $run->dispatched_by = $actorId;
                $run->accepted_at = null;
                $run->accepted_by = null;
                $run->completed_at = null;
                $run->completed_by = null;
                $run->stock_issue = null;
                $run->save();

                $this->event($order->order_id, 'kitchen_dispatch', null, 'queued', $actorId);
                return true;
            });
            if ($dispatched) $sent[] = $candidate->order_id;
        }

        return response()->json([
            'message' => PreferredLanguage::fromRequest($request) === 'en'
                ? count($sent) . ' due orders were sent to the kitchen.'
                : 'Đã gửi ' . count($sent) . ' đơn tới giao diện bếp.',
            'order_ids' => $sent,
        ]);
    }

    public function kitchenQueue(Request $request)
    {
        $this->requireKitchenAccount($request);
        $runs = KitchenOrderRun::whereIn('status', ['queued', 'cooking'])
            ->with(['order.bill', 'order.user', 'order.items.dish:dish_id,dish_name,dish_name_en', 'order.bookings', 'order.delivery'])
            ->get()
            ->filter(fn (KitchenOrderRun $run) => $run->order && $this->isKitchenRunnable($run->order, $run->status))
            ->sort(fn (KitchenOrderRun $left, KitchenOrderRun $right) => $this->comparePriority($left->order, $right->order))
            ->values();

        $runs->where('status', 'cooking')->each(fn (KitchenOrderRun $run) => $run->order->loadMissing([
            'items.dish.recipeMeasurements.ingredient',
            'items.dish.ingredientRules.ingredient',
        ]));

        return response()->json([
            'waiting' => $runs->where('status', 'queued')->map(fn (KitchenOrderRun $run) => $this->formatOrder($run->order))->values(),
            'cooking' => $runs->where('status', 'cooking')->map(fn (KitchenOrderRun $run) => $this->formatOrder($run->order, true))->values(),
        ]);
    }

    public function acceptAll(Request $request)
    {
        $this->requireKitchenAccount($request);
        $actorId = (int) $request->user()->user_id;
        return DB::transaction(function () use ($request, $actorId) {
            DB::select('SELECT pg_advisory_xact_lock(6142028)');
            $runs = KitchenOrderRun::where('status', 'queued')->with('order.bill')->get()
                ->sort(function (KitchenOrderRun $left, KitchenOrderRun $right) {
                    $demand = $left->demand_at->getTimestamp() <=> $right->demand_at->getTimestamp();
                    if ($demand !== 0) return $demand;
                    return $this->comparePriority($left->order, $right->order);
                })
                ->values();

            $accepted = [];
            $returned = [];
            $shortage = null;
            foreach ($runs as $index => $candidate) {
                try {
                    $didAccept = DB::transaction(function () use ($candidate, $actorId) {
                    $run = KitchenOrderRun::whereKey($candidate->order_id)->lockForUpdate()->first();
                    if (!$run || $run->status !== 'queued') return false;
                    $order = Order::with(['bill', 'bookings', 'delivery', 'items'])->whereKey($run->order_id)->lockForUpdate()->first();
                    if (!$order || !$this->isEligible($order)) {
                        $run->status = 'cancelled';
                        $run->save();
                        $this->event($candidate->order_id, 'kitchen_queue_removed', 'queued', 'cancelled', $actorId);
                        return false;
                    }

                    Stock::consumeReservationForOrder($order, $actorId);
                    $run->status = 'cooking';
                    $run->accepted_at = now();
                    $run->accepted_by = $actorId;
                    $run->stock_issue = null;
                    $run->save();
                    $this->event($order->order_id, 'kitchen_accept', 'queued', 'cooking', $actorId);
                    return true;
                    });
                    if ($didAccept) $accepted[] = $candidate->order_id;
                } catch (StockUnavailableException $exception) {
                    $shortage = Stock::shortagePayload(['status' => 'insufficient', 'out_of_stock' => $exception->issues]);
                    $returned = $this->returnUnacceptedOrders($runs->slice($index)->pluck('order_id')->all(), $candidate->order_id, $shortage, $actorId);
                    $this->notifyStockShortage($candidate->order_id, $returned, $shortage);
                    break;
                } catch (ValidationException $exception) {
                    $shortage = [
                        'message' => PreferredLanguage::fromRequest($request) === 'en'
                            ? 'An inventory reservation is no longer available. Restock or reconcile the order before retrying.'
                            : 'Không còn giữ được nguyên liệu cho đơn này. Vui lòng kiểm tra hoặc nhập kho trước khi thử lại.',
                        'out_of_stock' => [],
                        'validation_errors' => $exception->errors(),
                    ];
                    $returned = $this->returnUnacceptedOrders($runs->slice($index)->pluck('order_id')->all(), $candidate->order_id, $shortage, $actorId);
                    $this->notifyStockShortage($candidate->order_id, $returned, $shortage);
                    break;
                }
            }

            return response()->json([
                'accepted_order_ids' => $accepted,
                'returned_order_ids' => $returned,
                'shortage' => $shortage,
                'message' => $shortage['message'] ?? (PreferredLanguage::fromRequest($request) === 'en'
                    ? 'All available kitchen orders were accepted.' : 'Bếp đã nhận các đơn đang chờ.'),
            ]);
        });
    }

    public function markItemPrepared(Request $request, string $orderId, int $itemId)
    {
        $this->requireKitchenAccount($request);
        $actorId = (int) $request->user()->user_id;

        $result = DB::transaction(function () use ($orderId, $itemId, $actorId, $request) {
            $run = KitchenOrderRun::whereKey($orderId)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'cooking') return response()->json(['message' => $this->message($request, 'Đơn này không ở trạng thái đang nấu.', 'This order is not being cooked.')], 409);
            $item = OrderItem::where('order_id', $orderId)->whereKey($itemId)->lockForUpdate()->firstOrFail();
            if ($item->prepared_quantity >= $item->quantity) return response()->json(['message' => $this->message($request, 'Món này đã nấu đủ số lượng.', 'This dish has already been fully cooked.')], 409);

            $item->prepared_quantity++;
            $item->save();
            $this->event($orderId, 'kitchen_item_prepared', null, null, $actorId, 'item_id=' . $itemId . '; prepared=' . $item->prepared_quantity);
            $items = OrderItem::where('order_id', $orderId)->get();
            return response()->json([
                'order_id' => $orderId,
                'order_item_id' => $itemId,
                'prepared_quantity' => $item->prepared_quantity,
                'quantity' => $item->quantity,
                'order_ready_to_complete' => $items->every(fn (OrderItem $line) => $line->prepared_quantity >= $line->quantity),
            ]);
        });

        return $result;
    }

    public function completeOrder(Request $request, string $orderId)
    {
        $this->requireKitchenAccount($request);
        $actorId = (int) $request->user()->user_id;

        $completed = DB::transaction(function () use ($orderId, $actorId, $request) {
            $run = KitchenOrderRun::whereKey($orderId)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'cooking') return response()->json(['message' => $this->message($request, 'Đơn này không ở trạng thái đang nấu.', 'This order is not being cooked.')], 409);
            $order = Order::with(['items', 'bill', 'delivery'])->whereKey($orderId)->lockForUpdate()->firstOrFail();
            if ($order->items->isEmpty() || $order->items->contains(fn (OrderItem $item) => $item->prepared_quantity < $item->quantity)) {
                return response()->json(['message' => $this->message($request, 'Cần nấu đủ tất cả các phần trước khi báo hoàn tất đơn.', 'Every portion must be cooked before completing the order.')], 409);
            }

            $run->status = 'completed';
            $run->completed_at = now();
            $run->completed_by = $actorId;
            $run->save();
            $this->event($orderId, 'kitchen_order_completed', 'cooking', 'completed', $actorId);
            $this->notifyOrderCompleted($order);
            return true;
        });

        if ($completed !== true) return $completed;
        return response()->json(['order_id' => $orderId, 'status' => 'completed']);
    }

    private function eligibleOrders()
    {
        $now = now();
        $eligibleBookingStatuses = BookingTable::persistedStatuses(['scheduled', 'diner_arrived']);

        return Order::with([
            'bill', 'user', 'items.dish:dish_id,dish_name,dish_name_en',
            'bookings', 'delivery', 'kitchenRun',
        ])
            ->whereHas('items')
            ->whereHas('bill', fn ($bill) => $bill->whereNotNull('payment_confirmed_at'))
            ->where(function ($orders) use ($now, $eligibleBookingStatuses) {
                $orders->whereHas('delivery', fn ($delivery) => $delivery
                    ->where('D_payment_status', 'paid')
                    ->where('delivery_status', 'scheduled')
                    ->where(fn ($estimate) => $estimate->whereNull('preparation_estimated_at')
                        ->orWhere('preparation_estimated_at', '<=', $now)))
                    ->orWhere(function ($bookingOrders) use ($now, $eligibleBookingStatuses) {
                        $bookingOrders->whereDoesntHave('delivery')
                            ->whereHas('bookings')
                            ->whereDoesntHave('bookings', fn ($booking) => $booking->where(function ($invalid) use ($now, $eligibleBookingStatuses) {
                                $invalid->where('B_payment_status', '!=', 'paid')
                                    ->orWhereNotIn('booking_status', $eligibleBookingStatuses)
                                    ->orWhereNull('preparation_estimated_at')
                                    ->orWhere('preparation_estimated_at', '>', $now);
                            }));
                    });
            })
            ->where(fn ($orders) => $orders->whereDoesntHave('kitchenRun')
                ->orWhereHas('kitchenRun', fn ($run) => $run->where('status', 'returned_to_admin')))
            ->get();
    }

    private function isEligible(Order $order): bool
    {
        if ($order->items->isEmpty() || !$order->bill || !$order->bill->payment_confirmed_at) return false;
        if ($order->delivery) {
            $delivery = $order->delivery;
            return $delivery->D_payment_status === 'paid'
                && $delivery->delivery_status === 'scheduled'
                && ($delivery->preparation_estimated_at === null || !$delivery->preparation_estimated_at->isFuture());
        }

        $bookings = $order->bookings;
        return $bookings->isNotEmpty()
            && $bookings->every(fn (BookingTable $booking) => $booking->B_payment_status === 'paid'
                && in_array($booking->booking_status, ['scheduled', 'diner_arrived'], true)
                && $booking->preparation_estimated_at !== null
                && !$booking->preparation_estimated_at->isFuture());
    }

    private function isKitchenRunnable(Order $order, string $runStatus): bool
    {
        if ($runStatus === 'queued') return $this->isEligible($order);
        if ($runStatus !== 'cooking' || $order->stock_deducted_at === null) return false;
        if ($order->delivery) return $order->delivery->D_payment_status === 'paid' && in_array($order->delivery->delivery_status, ['scheduled', 'preparing'], true);
        return $order->bookings->isNotEmpty() && $order->bookings->every(fn (BookingTable $booking) => $booking->B_payment_status === 'paid'
            && in_array($booking->booking_status, ['scheduled', 'preparing', 'prepared', 'diner_arrived', 'dining'], true));
    }

    private function demandAt(Order $order): Carbon
    {
        if ($order->delivery) {
            return $order->delivery->ship_at
                ?? $order->delivery->estimated_completion_at
                ?? $order->delivery->preparation_estimated_at
                ?? $order->created_at
                ?? now();
        }
        $times = $order->bookings->map(fn (BookingTable $booking) => $booking->startsAt());
        return $times->max() ?? $order->created_at ?? now();
    }

    private function comparePriority(?Order $left, ?Order $right): int
    {
        if (!$left || !$right) return $left ? -1 : ($right ? 1 : 0);
        $demandCompare = $this->demandAt($left)->getTimestamp() <=> $this->demandAt($right)->getTimestamp();
        if ($demandCompare !== 0) return $demandCompare;

        [$leftDate, $leftSequence] = $this->orderCodeParts($left);
        [$rightDate, $rightSequence] = $this->orderCodeParts($right);
        return ($leftDate <=> $rightDate) ?: (($leftSequence <=> $rightSequence) ?: strcmp((string) $left->order_id, (string) $right->order_id));
    }

    private function orderCodeParts(Order $order): array
    {
        $code = (string) ($order->bill?->bill_id ?? $order->order_id);
        $date = 0;
        if (preg_match('/\A(\d{6})/', $code, $matches)) {
            try { $date = Carbon::createFromFormat('!dmy', $matches[1])->getTimestamp(); } catch (\Throwable) {}
        }
        $orderId = (string) $order->order_id;
        $sequence = preg_match('/\A\d{6}(\d+)\z/', $orderId, $matches) ? (int) $matches[1] : PHP_INT_MAX;
        if ($date === 0) $date = $order->created_at?->getTimestamp() ?? 0;
        return [$date, $sequence];
    }

    private function formatOrder(Order $order, bool $includeRecipe = false): array
    {
        return [
            'order_id' => (string) $order->order_id,
            'bill_id' => (string) ($order->bill?->bill_id ?? $order->order_id),
            'order_type' => $order->delivery ? 'delivery' : 'booking_table',
            'username' => $order->user?->username,
            'demand_at' => $this->demandAt($order)->toIso8601String(),
            'preparation_estimated_at' => ($order->delivery?->preparation_estimated_at ?? $order->bookings->first()?->preparation_estimated_at)?->toIso8601String(),
            'items' => $order->items->map(function (OrderItem $item) use ($includeRecipe) {
                $dish = $item->dish;
                $line = [
                    'order_item_id' => (int) $item->order_item_id,
                    'dish_id' => (int) $item->dish_id,
                    'dish_name' => $dish?->dish_name,
                    'dish_name_en' => $dish?->dish_name_en,
                    'quantity' => (int) $item->quantity,
                    'prepared_quantity' => (int) $item->prepared_quantity,
                    'price_tier' => $item->price_tier,
                ];
                if (!$includeRecipe) return $line;
                $line['recipe'] = [
                    'ingredients' => $dish?->ingredients,
                    'ingredients_en' => $dish?->ingredients_en,
                    'instructions' => $dish?->recipe_instructions,
                    'instructions_en' => $dish?->recipe_instructions_en,
                    'measurements' => ($dish?->recipeMeasurements ?? collect())->map(fn ($measurement) => [
                        'ingredient_name' => $measurement->ingredient?->ingredient_name_vi,
                        'ingredient_name_en' => $measurement->ingredient?->ingredient_name,
                        'unit' => $measurement->quantity_unit,
                        'low' => $measurement->quantity_low,
                        'standard' => $measurement->quantity_standard,
                        'high' => $measurement->quantity_high,
                    ])->values(),
                ];
                return $line;
            })->values(),
            'kitchen_status' => $order->kitchenRun?->status,
            'stock_issue' => $order->kitchenRun?->stock_issue,
        ];
    }

    private function returnUnacceptedOrders(array $orderIds, string $blockedBy, array $shortage, int $actorId): array
    {
        return DB::transaction(function () use ($orderIds, $blockedBy, $shortage, $actorId) {
            $returned = [];
            foreach ($orderIds as $orderId) {
                $run = KitchenOrderRun::whereKey($orderId)->lockForUpdate()->first();
                if (!$run || $run->status !== 'queued') continue;
                $run->status = 'returned_to_admin';
                $run->stock_issue = array_merge($shortage, ['blocked_by_order_id' => $blockedBy]);
                $run->save();
                $this->event($orderId, 'kitchen_stock_shortage_return', 'queued', 'returned_to_admin', $actorId, 'blocked_by=' . $blockedBy);
                $returned[] = $orderId;
            }
            return $returned;
        });
    }

    private function notifyOrderCompleted(Order $order): void
    {
        $billId = (string) ($order->bill?->bill_id ?? $order->order_id);
        $kindVi = $order->delivery ? 'Đơn ship' : 'Đơn đặt bàn';
        $kindEn = $order->delivery ? 'Delivery order' : 'Table booking';
        $users = User::where('role', 'admin')->get();
        foreach ($users as $user) {
            $english = $user->preferred_language === 'en';
            UserNotification::firstOrCreate(
                ['event_key' => 'kitchen-order-completed:' . $user->user_id . ':' . $order->order_id],
                [
                    'user_id' => $user->user_id,
                    'type' => 'kitchen_order_completed',
                    'title' => $english ? 'Kitchen finished cooking' : 'Bếp đã nấu xong đơn',
                    'message' => $english
                        ? "{$kindEn} invoice {$billId} is fully cooked. Please confirm that the food is ready."
                        : "{$kindVi} {$billId} đã hoàn tất nấu. Vui lòng xác nhận món ăn đã sẵn sàng.",
                ]
            );
        }
    }

    private function notifyStockShortage(string $blockedOrderId, array $returnedIds, array $shortage): void
    {
        $blocked = Order::with('bill')->whereKey($blockedOrderId)->first();
        $billId = (string) ($blocked?->bill?->bill_id ?? $blockedOrderId);
        $users = User::where('role', 'admin')->get();
        foreach ($users as $user) {
            $english = $user->preferred_language === 'en';
            $notice = $english
                ? "Not enough stock to continue cooking. Restock ingredients. The shortage stopped at invoice {$billId}; " . count($returnedIds) . ' order(s) were returned to staff interaction.'
                : "Kho không đủ để tiếp tục nấu ăn cho các đơn hàng. Vui lòng thực hiện nhập kho. Đơn {$billId} thiếu kho; " . count($returnedIds) . ' đơn đã được trả về mục Tương tác nhân viên.';
            UserNotification::firstOrCreate(
                ['event_key' => 'kitchen-stock-shortage:' . $user->user_id . ':' . $blockedOrderId . ':' . now()->format('YmdHis')],
                [
                    'user_id' => $user->user_id,
                    'type' => 'kitchen_stock_shortage',
                    'title' => $english ? 'Kitchen stopped because of low stock' : 'Bếp tạm dừng vì thiếu kho',
                    'message' => $notice,
                ]
            );
        }
    }

    private function event(string $orderId, string $action, ?string $from, ?string $to, ?int $actorId, ?string $reason = null): void
    {
        OrderWorkflowEvent::create([
            'order_id' => $orderId,
            'target_type' => 'kitchen',
            'target_id' => $orderId,
            'action' => $action,
            'from_state' => $from,
            'to_state' => $to,
            'reason' => $reason,
            'actor_id' => $actorId,
            'created_at' => now(),
        ]);
    }

    private function requireKitchenAccount(Request $request): void
    {
        if ($request->user()?->role !== 'kitchen') abort(403);
    }

    private function message(Request $request, string $vi, string $en): string
    {
        return PreferredLanguage::fromRequest($request) === 'en' ? $en : $vi;
    }
}
