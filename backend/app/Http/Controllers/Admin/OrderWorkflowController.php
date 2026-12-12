<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BookingTable;
use App\Models\Delivery;
use App\Models\KitchenOrderRun;
use App\Models\Order;
use App\Models\OrderWorkflowEvent;
use App\Models\RefundRequest;
use App\Models\Stock;
use App\Models\User;
use App\Support\PreferredLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderWorkflowController extends Controller
{
    public function booking(Request $request, string $orderId)
    {
        $data = $request->validate([
            'action' => 'required|in:accept,reject,prep_start,ready,guest_arrived,guest_left,extend_minutes,guest_late_leave',
            'minutes' => 'nullable|integer|min:5|max:120',
            'reason' => 'required_if:action,guest_late_leave|nullable|string|min:3|max:400',
        ]);
        $rows = BookingTable::where('order_id', $orderId)->get();
        if ($rows->isEmpty()) return response()->json(['message' => $this->workflowMessage($request, 'Không tìm thấy đặt bàn.', 'Booking not found.')], 404);

        $action = $data['action'];
        $dispatchActions = ['accept', 'reject', 'guest_arrived', 'guest_left', 'extend_minutes', 'guest_late_leave'];
        $kitchenActions = ['prep_start', 'ready'];
        if (in_array($action, $dispatchActions, true) && !$request->user()->hasOrderTaskPermission('dispatch')) {
            return response()->json(['message' => $this->workflowMessage($request, 'Cần quyền quản trị hoặc điều phối.', 'Admin or dispatch permission is required.')], 403);
        }
        if (in_array($action, $kitchenActions, true) && !$request->user()->hasOrderTaskPermission('kitchen')) {
            return response()->json(['message' => $this->workflowMessage($request, 'Cần quyền bếp.', 'Kitchen permission is required.')], 403);
        }

        $actorId = (int) $request->user()->user_id;

        return DB::transaction(function () use ($orderId, $action, $data, $actorId, $request) {
            $rows = BookingTable::where('order_id', $orderId)->orderBy('booking_id')->lockForUpdate()->get();
            $order = Order::with('items', 'bill', 'user')->whereKey($orderId)->lockForUpdate()->firstOrFail();
            if ($rows->contains(fn ($row) => !in_array($row->booking_status, ['waiting_approval', 'scheduled', 'preparing', 'prepared', 'diner_arrived', 'dining', 'guest_left', 'no_show', 'completed', 'converted_to_delivery'], true))) {
                return response()->json(['message' => $this->workflowMessage($request, 'Trạng thái đặt bàn hiện không cho phép thao tác này.', 'The booking state does not allow this action.')], 409);
            }
            if ($rows->contains(fn ($row) => $row->B_payment_status !== 'paid')) {
                return response()->json(['message' => $this->workflowMessage($request, 'Cần xác nhận thanh toán thành công trước.', 'Payment must be confirmed first.')], 409);
            }

            $status = $rows->first()->booking_status;
            $at = now();
            $workflowReason = null;
            if ($action === 'accept' && $status === 'waiting_approval') {
                $plan = Stock::planOrder($order);
                $this->reserveAcceptedOrder($order, $plan['date'], $actorId);
                if ($order->items->isNotEmpty() && $rows->first()->preparation_estimated_at === null) {
                    $fallbackEstimate = $rows->first()->startsAt()->subMinutes(Delivery::preparationMinutesForOrder($order));
                    foreach ($rows as $row) $row->preparation_estimated_at = $fallbackEstimate;
                }
                foreach ($rows as $row) {
                    $row->booking_status = 'scheduled';
                    $row->reviewed_at = $at;
                    $row->save();
                }
            } elseif ($action === 'reject' && $status === 'waiting_approval') {
                $paymentStatus = $this->recordAdminRejectionRefund($order, $actorId, $request);
                foreach ($rows as $row) {
                    $row->booking_status = 'rejected';
                    $row->B_payment_status = $paymentStatus;
                    $row->save();
                }
                Stock::releaseReservationForOrder($order, 'admin_rejected_before_cooking', $actorId);
            } elseif ($action === 'prep_start' && in_array($status, ['scheduled', 'diner_arrived'], true)) {
                if ($order->items->isEmpty()) return response()->json(['message' => $this->workflowMessage($request, 'Đặt bàn này không có món đặt trước để chuẩn bị.', 'This booking has no prepaid dishes to prepare.')], 409);
                if ($rows->first()->preparation_started_at !== null) return response()->json(['message' => $this->workflowMessage($request, 'Bếp đã bắt đầu chuẩn bị món.', 'Kitchen preparation was already started.')], 409);
                if ($rows->first()->preparation_estimated_at === null) return response()->json(['message' => $this->workflowMessage($request, 'Bếp cần có giờ chuẩn bị dự kiến trước khi bắt đầu.', 'A preparation estimate is required before kitchen can start.')], 409);
                if ($rows->first()->preparation_estimated_at && $at->lt($rows->first()->preparation_estimated_at)) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Chưa tới giờ bắt đầu chuẩn bị dự kiến.', 'The estimated preparation window has not started.')], 422);
                }
                if ($at->format('H:i:s') < '07:00:00') {
                    return response()->json(['message' => $this->workflowMessage($request, 'Bếp không thể bắt đầu chuẩn bị trước 07:00.', 'Kitchen preparation cannot start before 07:00.')], 422);
                }
                $kitchenRun = KitchenOrderRun::whereKey($orderId)->lockForUpdate()->first();
                if (!$this->kitchenCanConfirmPreparation($kitchenRun, $order)) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Bếp cần nhận đơn và bắt đầu nấu trước khi xác nhận với khách.', 'The kitchen must accept and start cooking before this can be confirmed to the customer.')], 409);
                }
                if ($kitchenRun->status === 'completed') {
                    $workflowReason = $this->workflowMessage(
                        $request,
                        'Admin xác nhận bắt đầu sau khi bếp đã nấu xong; mốc bắt đầu được đối soát theo thời điểm bếp nhận đơn.',
                        'Admin confirmed preparation after the kitchen had completed cooking; the start time was reconciled to when the kitchen accepted the order.'
                    );
                }
                foreach ($rows as $row) {
                    $row->booking_status = 'preparing';
                    $row->preparation_started_at = $kitchenRun->accepted_at;
                    $row->save();
                }
            } elseif ($action === 'ready' && in_array($status, ['preparing', 'diner_arrived'], true)) {
                if ($rows->first()->preparation_started_at === null || $order->stock_deducted_at === null) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Bếp cần xác nhận bắt đầu chuẩn bị trước khi báo món sẵn sàng.', 'Kitchen must confirm preparation before marking dishes ready.')], 409);
                }
                $kitchenRun = \App\Models\KitchenOrderRun::whereKey($orderId)->lockForUpdate()->first();
                if (!$kitchenRun || $kitchenRun->status !== 'completed') return response()->json(['message' => $this->workflowMessage($request, 'Bếp chưa báo hoàn tất toàn bộ phần món của đơn này.', 'The kitchen has not reported all portions in this order as cooked.')], 409);
                if ($rows->first()->ready_at) return response()->json(['message' => $this->workflowMessage($request, 'Món đã được đánh dấu sẵn sàng.', 'Dishes were already marked ready.')], 409);
                foreach ($rows as $row) {
                    $row->ready_at = $at;
                    if ($row->guest_arrived_at) {
                        $row->booking_status = 'dining';
                        $row->served_at = $at;
                    } else {
                        $row->booking_status = 'prepared';
                    }
                    $row->save();
                }
                if ($rows->first()->guest_arrived_at) app(\App\Services\DishRankingService::class)->recompute();
            } elseif ($action === 'guest_arrived' && in_array($status, ['scheduled', 'preparing', 'prepared', 'diner_arrived', 'dining'], true)) {
                if ($rows->first()->guest_arrived_at !== null) return response()->json(['status' => 'success']);
                if (!$rows->first()->customer_arrival_reported_at) return response()->json(['message' => $this->workflowMessage($request, 'Khách chưa báo đã đến.', 'The customer has not reported arrival.')], 409);
                $bookingStart = $rows->map(fn ($row) => $row->startsAt())->max();
                if ($bookingStart && $at->lt($bookingStart)) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Không thể ghi nhận khách đến trước giờ đặt bàn.', 'Guest arrival cannot be recorded before the scheduled booking time.')], 422);
                }
                foreach ($rows as $row) {
                    $row->booking_status = $row->ready_at ? 'dining' : 'diner_arrived';
                    $row->guest_arrived_at = $at;
                    $row->save();
                }
                if ($rows->first()->ready_at) {
                    foreach ($rows as $row) { $row->booking_status = 'dining'; $row->served_at = $at; $row->save(); }
                    app(\App\Services\DishRankingService::class)->recompute();
                }
            } elseif ($action === 'guest_left' && $status === 'dining' && $rows->first()->customer_leave_reported_at && $rows->first()->ready_at && $rows->first()->guest_arrived_at) {
                foreach ($rows as $row) {
                    $row->booking_status = 'completed';
                    $row->guest_left_at = $at;
                    $row->table_ready_at = $at;
                    $row->save();
                }
                app(\App\Services\DishRankingService::class)->recompute();
            } elseif ($action === 'guest_late_leave' && $status === 'guest_left') {
                if (!$rows->first()->guest_arrived_at || !$rows->first()->customer_leave_reported_at || $rows->first()->ready_at) return response()->json(['message' => $this->workflowMessage($request, 'Chỉ xác nhận bồi thường sau khi khách đã báo muốn về và món chưa sẵn sàng.', 'Confirm compensation only after the guest reports leaving while dishes are not ready.')], 409);
                if (strlen(trim((string) ($data['reason'] ?? ''))) < 3) return response()->json(['message' => $this->workflowMessage($request, 'Cần nhập lý do bồi thường.', 'A compensation reason is required.')], 422);
                // This compensation is settled by the restaurant in person. Keep the
                // website payment record truthful; only record the booking outcome.
                foreach ($rows as $row) { $row->booking_status = 'compensated'; $row->guest_left_at = $at; $row->save(); }
                Stock::restoreForOrder($order, 'booking_compensation_before_cooking', $actorId);
                \App\Models\KitchenOrderRun::where('order_id', $orderId)->whereIn('status', ['queued', 'cooking'])->update(['status' => 'cancelled', 'updated_at' => $at]);
            } elseif ($action === 'extend_minutes' && in_array($status, ['scheduled', 'preparing', 'prepared', 'diner_arrived', 'dining'], true)) {
                $end = $rows->first()->startsAt()->setTimeFromTimeString((string) $rows->first()->end_time)->addMinutes((int) ($data['minutes'] ?? 0));
                foreach ($rows as $row) {
                    $row->end_time = $end->format('H:i:s');
                    $row->save();
                }
            } else {
                return response()->json(['message' => $this->workflowMessage($request, 'Thao tác không hợp lệ với trạng thái hiện tại.', 'Action is not valid for the current state.')], 409);
            }

            OrderWorkflowEvent::create([
                'order_id' => $orderId,
                'target_type' => 'booking',
                'target_id' => $orderId,
                'action' => $action,
                'from_state' => $status,
                'to_state' => $rows->first()->booking_status,
                'reason' => $action === 'guest_late_leave' ? trim((string) $data['reason']) : ($action === 'prep_start' ? $workflowReason : null),
                'actor_id' => $actorId,
                'created_at' => $at,
            ]);
            if ($action === 'prep_start' && $order->user && $order->bill) {
                $english = $order->user->preferred_language === 'en';
                $message = $english
                    ? "Your booking {$order->bill->bill_id} is being prepared. Please plan your visit to the restaurant."
                    : "Đơn đặt bàn {$order->bill->bill_id} của bạn đang trong quá trình nấu, vui lòng sắp xếp thời gian đến nhà hàng ăn.";
                app(\App\Services\UserNotificationService::class)->record($order->user, 'booking_reminder', $english ? 'Booking preparation started' : 'Đơn đặt bàn đang được chuẩn bị', $message, "booking-preparation-started:{$orderId}");
                if ($order->user->email && app(\App\Services\UserNotificationService::class)->isEnabled($order->user, 'booking_reminder', 'email')) {
                    try { \Illuminate\Support\Facades\Mail::to($order->user->email)->send(new \App\Mail\OrderNotificationMail($order->bill, $message, $english ? 'en' : 'vi')); }
                    catch (\Throwable $exception) { report(new \RuntimeException('Booking preparation email could not be sent.')); }
                }
            }
            return response()->json(['status' => 'success']);
        });
    }

    /** Queue one VNPay refund request when the restaurant rejects a paid order. */
    private function recordAdminRejectionRefund(Order $order, int $actorId, Request $request, ?string $reason = null): string
    {
        $bill = $order->bill;
        if (!$bill || strtolower((string) $bill->payment_method) !== 'vnpay' || !$bill->payment_confirmed_at) {
            throw \Illuminate\Validation\ValidationException::withMessages(['payment' => 'Đơn thanh toán cũ không qua VNPay; cần đối soát thủ công trước khi từ chối.']);
        }
        $user = User::whereKey($order->user_id)->lockForUpdate()->firstOrFail();
        $amount = round((float) ($bill->sale_off_total_price ?? $bill->total_price ?? $order->subtotal_price), 2);
        $refund = RefundRequest::firstOrCreate(
            ['order_id' => $order->order_id],
            [
                'user_id' => $user->user_id,
                'refund_method' => 'vnpay',
                'status' => 'pending',
                'amount' => $amount,
                'customer_cancelled' => false,
                'source_payment_method' => (string) $bill?->payment_method,
                'request_reason' => $reason ?? (PreferredLanguage::fromRequest($request) === 'en'
                    ? 'Restaurant rejected the paid order; refund handling was recorded by workflow.'
                    : 'Nhà hàng từ chối đơn đã thanh toán; hệ thống đã ghi nhận nhánh hoàn tiền.'),
                'idempotency_key' => 'admin-rejection-refund:' . $order->order_id,
                'requested_by' => $actorId,
                'processed_by' => null,
                'requested_at' => now(),
            ]
        );
        return 'refund_pending';
    }

    public function delivery(Request $request, string $deliveryId)
    {
        $data = $request->validate([
            'action' => 'required|in:accept,reject,prep_start,ready,start_delivery,confirm_arrival,cancel',
            'reason' => 'required_if:action,cancel|nullable|string|min:3|max:300',
        ]);
        $action = $data['action'];
        $user = $request->user();
        $dispatchActions = ['accept', 'reject', 'start_delivery', 'confirm_arrival', 'cancel'];
        $kitchenActions = ['prep_start', 'ready'];
        if (in_array($action, $dispatchActions, true) && !$user->hasOrderTaskPermission('dispatch')) {
            return response()->json(['message' => $this->workflowMessage($request, 'Cần quyền quản trị hoặc điều phối.', 'Admin or dispatch permission is required.')], 403);
        }
        if (in_array($action, $kitchenActions, true) && !$user->hasOrderTaskPermission('kitchen')) {
            return response()->json(['message' => $this->workflowMessage($request, 'Cần quyền bếp.', 'Kitchen permission is required.')], 403);
        }

        $actorId = (int) $user->user_id;
        return DB::transaction(function () use ($deliveryId, $action, $data, $actorId, $user, $request) {
            $delivery = Delivery::with('order.items', 'order.user', 'order.bill')->whereKey($deliveryId)->lockForUpdate()->firstOrFail();
            if ($delivery->D_payment_status !== 'paid') {
                return response()->json(['message' => $this->workflowMessage($request, 'Cần xác nhận thanh toán thành công trước.', 'Payment must be confirmed first.')], 409);
            }
            $status = $delivery->delivery_status;
            $at = now();
            $reconciledAfterKitchenCompletion = false;
            $assignedCourier = (int) $delivery->courier_user_id === $actorId;

            if ($action === 'accept' && $status === 'waiting_approval') {
                $plan = Stock::planOrder($delivery->order);
                $this->reserveAcceptedOrder($delivery->order, $plan['date'], $actorId);
                $delivery->reviewed_at = $at;
                $delivery->delivery_status = 'scheduled';
            } elseif ($action === 'reject' && $status === 'waiting_approval') {
                $delivery->rejection_reason = $data['reason'] ?? null;
                $delivery->reviewed_at = $at;
                $delivery->delivery_status = 'rejected';
                $delivery->D_payment_status = $this->recordAdminRejectionRefund($delivery->order, $actorId, $request, $data['reason'] ?? null);
                Stock::releaseReservationForOrder($delivery->order, 'admin_rejected_before_cooking', $actorId);
            } elseif ($action === 'prep_start' && $status === 'scheduled') {
                if ($delivery->preparation_estimated_at && $at->lt($delivery->preparation_estimated_at)) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Chưa tới giờ bắt đầu chuẩn bị dự kiến.', 'The estimated preparation window has not started.')], 422);
                }
                $run = KitchenOrderRun::whereKey($delivery->order_id)->lockForUpdate()->first();
                if (!$this->kitchenCanConfirmPreparation($run, $delivery->order)) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Đơn phải được bếp nhận trước khi bắt đầu chuẩn bị.', 'Kitchen must accept the order before preparation can start.')], 409);
                }
                $reconciledAfterKitchenCompletion = $run->status === 'completed';
                $delivery->delivery_status = 'preparing';
                $delivery->preparation_started_at = $run->accepted_at;
                if (!$delivery->preferred_delivery_time) {
                    $prepMinutes = Delivery::preparationMinutesForOrder($delivery->order);
                    $delivery->preparation_estimated_at = $run->accepted_at;
                    $delivery->ship_at = $run->accepted_at->copy()->addMinutes($prepMinutes);
                    $delivery->estimated_completion_at = $delivery->ship_at->copy()->addMinutes((int) ($delivery->estimated_duration_minutes ?? 0));
                }
            } elseif ($action === 'ready' && $status === 'preparing' && !$delivery->ready_at) {
                $run = \App\Models\KitchenOrderRun::whereKey($delivery->order_id)->first();
                if (!$run || $run->status !== 'completed') {
                    return response()->json(['message' => $this->workflowMessage($request, 'Bếp phải hoàn tất đơn trước khi xác nhận đã chuẩn bị.', 'Kitchen must complete the order before it can be marked prepared.')], 409);
                }
                $delivery->delivery_status = 'prepared';
                $delivery->ready_at = $at;
            } elseif ($action === 'start_delivery' && $status === 'prepared') {
                if (!$delivery->courier_user_id || !$delivery->courier_dispatch_published_at) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Shipper cần nhận đơn trước khi bắt đầu giao.', 'A courier must claim the order before dispatch can start.')], 409);
                }
                if (!$delivery->ready_at || !$delivery->preparation_started_at || !$delivery->order->stock_deducted_at) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Bếp phải hoàn tất chuẩn bị trước khi bắt đầu giao.', 'Kitchen preparation must be completed before dispatch can start.')], 409);
                }
                $delivery->delivery_status = 'shipping';
                $delivery->delivery_started_at = $at;
            } elseif ($action === 'confirm_arrival' && $status === 'shipping') {
                if (!$delivery->delivery_started_at || !$delivery->courier_arrived_at) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Shipper phải báo đã tới trước khi xác nhận hàng đã đến.', 'The courier must report arrival before dispatch confirms delivery arrival.')], 409);
                }
                $delivery->delivery_status = 'awaiting_customer';
            } elseif ($action === 'cancel' && in_array($status, ['waiting_approval', 'scheduled', 'preparing', 'prepared'], true)) {
                if ($delivery->preparation_started_at || $delivery->order->stock_deducted_at) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Không thể hủy sau khi bếp đã bắt đầu chuẩn bị.', 'Cancellation is not allowed after kitchen preparation starts.')], 409);
                }
                $delivery->delivery_status = 'cancelled';
                $delivery->rejection_reason = $data['reason'] ?? null;
                Stock::releaseReservationForOrder($delivery->order, 'admin_cancelled_before_cooking', $actorId);
                $delivery->D_payment_status = $this->recordAdminRejectionRefund($delivery->order, $actorId, $request, $data['reason'] ?? null);
            } else {
                return response()->json(['message' => $this->workflowMessage($request, 'Thao tác không hợp lệ với trạng thái hiện tại.', 'Action is not valid for the current state.')], 409);
            }

            $delivery->save();
            $event = OrderWorkflowEvent::create([
                'order_id' => $delivery->order_id,
                'target_type' => 'delivery',
                'target_id' => $delivery->delivery_id,
                'action' => $action,
                'from_state' => $status,
                'to_state' => $delivery->delivery_status,
                'reason' => $action === 'prep_start' && $reconciledAfterKitchenCompletion
                    ? $this->workflowMessage($request, 'Admin ghi nhận bước bắt đầu sau khi bếp đã báo nấu xong.', 'Admin recorded the kitchen start after the kitchen had already completed cooking.')
                    : ($data['reason'] ?? null),
                'actor_id' => $actorId,
                'created_at' => $at,
            ]);
            $notifications = app(\App\Services\UserNotificationService::class);
            if ($action === 'prep_start' && $delivery->order->user) {
                $notifications->sendDeliveryPreparationStarted($delivery->order->user, $delivery, $event->workflow_event_id);
            }
            if ($action === 'start_delivery' && $delivery->order->user) {
                $notifications->sendDeliveryInTransit($delivery->order->user, $delivery, $event->workflow_event_id);
            }
            if ($action === 'confirm_arrival' && $delivery->order->user) {
                $notifications->sendDeliveryArrived($delivery->order->user, $delivery, $event->workflow_event_id);
            }
            return response()->json(['status' => 'success', 'data' => $delivery->fresh()]);
        });
    }

    private function reserveAcceptedOrder(Order $order, string $date, int $actorId): void
    {
        try {
            Stock::reserveForOrder($order, $date, $actorId);
        } catch (\App\Exceptions\StockUnavailableException $exception) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'ingredients' => Stock::shortagePayload(['out_of_stock' => $exception->issues])['message'],
            ]);
        }
    }

    private function kitchenCanConfirmPreparation(?KitchenOrderRun $run, Order $order): bool
    {
        if (!$run || !in_array($run->status, ['cooking', 'completed'], true)
            || !$run->accepted_at || !$order->stock_deducted_at) {
            return false;
        }
        if ($run->status === 'cooking') return true;

        return $run->completed_at !== null
            && $order->items->isNotEmpty()
            && $order->items->every(fn ($item) => (int) $item->prepared_quantity >= (int) $item->quantity);
    }

    private function workflowMessage(Request $request, string $vi, string $en): string
    {
        return PreferredLanguage::fromRequest($request) === 'en' ? $en : $vi;
    }
}
