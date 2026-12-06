<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BookingTable;
use App\Models\Delivery;
use App\Models\DeliveryReceiptCode;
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
            if ($rows->contains(fn ($row) => !in_array($row->booking_status, ['waiting_review', 'awaiting_review', 'confirmed', 'preparing', 'guest_arrived', 'served', 'guest_left', 'no_show', 'completed', 'converted_to_delivery'], true))) {
                return response()->json(['message' => $this->workflowMessage($request, 'Trạng thái đặt bàn hiện không cho phép thao tác này.', 'The booking state does not allow this action.')], 409);
            }
            if ($rows->contains(fn ($row) => $row->B_payment_status !== 'paid')) {
                return response()->json(['message' => $this->workflowMessage($request, 'Cần xác nhận thanh toán thành công trước.', 'Payment must be confirmed first.')], 409);
            }

            $status = $rows->first()->booking_status;
            $at = now();
            if ($action === 'accept' && $status === 'awaiting_review') {
                if ($order->items->isNotEmpty() && $rows->first()->preparation_estimated_at === null) {
                    $fallbackEstimate = $rows->first()->startsAt()->subMinutes(Delivery::preparationMinutesForOrder($order));
                    foreach ($rows as $row) $row->preparation_estimated_at = $fallbackEstimate;
                }
                foreach ($rows as $row) {
                    $row->booking_status = 'confirmed';
                    $row->reviewed_at = $at;
                    $row->save();
                }
            } elseif ($action === 'reject' && $status === 'awaiting_review') {
                $paymentStatus = $this->recordAdminRejectionRefund($order, $actorId, $request);
                foreach ($rows as $row) {
                    $row->booking_status = 'rejected';
                    $row->B_payment_status = $paymentStatus;
                    $row->save();
                }
                Stock::releaseReservationForOrder($order, 'admin_rejected_before_cooking', $actorId);
            } elseif ($action === 'prep_start' && in_array($status, ['confirmed', 'guest_arrived'], true)) {
                if ($order->items->isEmpty()) return response()->json(['message' => $this->workflowMessage($request, 'Đặt bàn này không có món đặt trước để chuẩn bị.', 'This booking has no prepaid dishes to prepare.')], 409);
                if ($rows->first()->preparation_started_at !== null) return response()->json(['message' => $this->workflowMessage($request, 'Bếp đã bắt đầu chuẩn bị món.', 'Kitchen preparation was already started.')], 409);
                if ($rows->first()->preparation_estimated_at === null) return response()->json(['message' => $this->workflowMessage($request, 'Bếp cần có giờ chuẩn bị dự kiến trước khi bắt đầu.', 'A preparation estimate is required before kitchen can start.')], 409);
                if ($rows->first()->preparation_estimated_at && $at->lt($rows->first()->preparation_estimated_at)) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Chưa tới giờ bắt đầu chuẩn bị dự kiến.', 'The estimated preparation window has not started.')], 422);
                }
                if ($at->format('H:i:s') < '07:00:00') {
                    return response()->json(['message' => $this->workflowMessage($request, 'Bếp không thể bắt đầu chuẩn bị trước 07:00.', 'Kitchen preparation cannot start before 07:00.')], 422);
                }
                Stock::consumeReservationForOrder($order, $actorId);
                foreach ($rows as $row) {
                    $row->booking_status = 'preparing';
                    $row->preparation_started_at = $at;
                    $row->save();
                }
            } elseif ($action === 'ready' && $status === 'preparing') {
                if ($rows->first()->preparation_started_at === null || $order->stock_deducted_at === null) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Bếp cần xác nhận bắt đầu chuẩn bị trước khi báo món sẵn sàng.', 'Kitchen must confirm preparation before marking dishes ready.')], 409);
                }
                if ($rows->first()->ready_at) return response()->json(['message' => $this->workflowMessage($request, 'Món đã được đánh dấu sẵn sàng.', 'Dishes were already marked ready.')], 409);
                foreach ($rows as $row) {
                    $row->ready_at = $at;
                    if ($row->guest_arrived_at) {
                        $row->booking_status = 'served';
                        $row->served_at = $at;
                    }
                    $row->save();
                }
                if ($rows->first()->guest_arrived_at) app(\App\Services\DishRankingService::class)->recompute();
            } elseif ($action === 'guest_arrived' && in_array($status, ['confirmed', 'preparing', 'guest_arrived'], true)) {
                if ($rows->first()->guest_arrived_at !== null) return response()->json(['status' => 'success']);
                if (!$rows->first()->customer_arrival_reported_at) return response()->json(['message' => $this->workflowMessage($request, 'Khách chưa báo đã đến.', 'The customer has not reported arrival.')], 409);
                $bookingStart = $rows->map(fn ($row) => $row->startsAt())->max();
                if ($bookingStart && $at->lt($bookingStart)) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Không thể ghi nhận khách đến trước giờ đặt bàn.', 'Guest arrival cannot be recorded before the scheduled booking time.')], 422);
                }
                foreach ($rows as $row) {
                    $row->booking_status = $row->ready_at ? 'served' : 'guest_arrived';
                    $row->guest_arrived_at = $at;
                    $row->save();
                }
                if ($rows->first()->ready_at) {
                    foreach ($rows as $row) { $row->booking_status = 'served'; $row->served_at = $at; $row->save(); }
                    app(\App\Services\DishRankingService::class)->recompute();
                }
            } elseif ($action === 'guest_left' && $status === 'served' && $rows->first()->customer_leave_reported_at && $rows->first()->ready_at && $rows->first()->guest_arrived_at) {
                foreach ($rows as $row) {
                    $row->booking_status = 'completed';
                    $row->guest_left_at = $at;
                    $row->table_ready_at = $at;
                    $row->save();
                }
                app(\App\Services\DishRankingService::class)->recompute();
            } elseif ($action === 'guest_late_leave' && in_array($status, ['guest_arrived', 'preparing'], true)) {
                if (!$rows->first()->guest_arrived_at || $rows->first()->ready_at) return response()->json(['message' => $this->workflowMessage($request, 'Chỉ dùng khi khách đã được xác nhận đến nhưng món chưa sẵn sàng.', 'Use this only after arrival is confirmed and before dishes are ready.')], 409);
                if (strlen(trim((string) ($data['reason'] ?? ''))) < 3) return response()->json(['message' => $this->workflowMessage($request, 'Cần nhập lý do bồi thường.', 'A compensation reason is required.')], 422);
                // This compensation is settled by the restaurant in person. Keep the
                // website payment record truthful; only record the booking outcome.
                foreach ($rows as $row) { $row->booking_status = 'compensated'; $row->guest_left_at = $at; $row->save(); }
                Stock::restoreForOrder($order, 'booking_compensation_before_cooking', $actorId);
            } elseif ($action === 'extend_minutes' && in_array($status, ['confirmed', 'preparing', 'guest_arrived', 'served'], true)) {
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
                'reason' => $action === 'guest_late_leave' ? trim((string) $data['reason']) : null,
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

    public function deliveryReceiptResult(Request $request, string $deliveryId)
    {
        if (!$request->user()?->hasOrderTaskPermission('dispatch')) {
            return response()->json(['message' => $this->workflowMessage($request, 'Cần quyền quản trị hoặc điều phối.', 'Admin or dispatch permission is required.')], 403);
        }

        Delivery::where('delivery_id', $deliveryId)->firstOrFail();
        $event = OrderWorkflowEvent::where('target_type', 'delivery')
            ->where('target_id', $deliveryId)
            ->where('action', 'verify_receipt_code')
            ->latest('workflow_event_id')
            ->first();

        return response()->json(['data' => $event ? [
            'id' => $event->workflow_event_id,
            'result' => $event->reason,
            'created_at' => $event->created_at,
        ] : null]);
    }

    public function delivery(Request $request, string $deliveryId)
    {
        $data = $request->validate([
            'action' => 'required|in:accept,reject,prep_start,ready,assign_courier,handoff,courier_received,start_delivery,courier_arrived,courier_fee_collected,request_receipt_code,verify_receipt_code,resume_delivery,reschedule,resolve_failure,delivered,failed,cancel',
            'reason' => 'required_if:action,resume_delivery|required_if:action,reschedule|required_if:action,cancel|nullable|string|min:3|max:300',
            'resolution_reason' => 'required_if:action,resolve_failure|string|min:3|max:450',
            'preparation_estimated_at' => 'nullable|date',
            'estimated_completion_at' => 'required_if:action,reschedule|nullable|date',
            'receipt_code' => 'required_if:action,verify_receipt_code|string|size:6',
            'courier_user_id' => 'required_if:action,assign_courier|integer|exists:users,user_id',
        ]);
        $action = $data['action'];
        $user = $request->user();
        $dispatchActions = ['accept', 'reject', 'handoff', 'assign_courier', 'start_delivery', 'resume_delivery', 'reschedule', 'resolve_failure', 'delivered', 'cancel', 'request_receipt_code'];
        $kitchenActions = ['prep_start', 'ready'];
        if (in_array($action, $dispatchActions, true) && !$user->hasOrderTaskPermission('dispatch')) {
            return response()->json(['message' => $this->workflowMessage($request, 'Cần quyền quản trị hoặc điều phối.', 'Admin or dispatch permission is required.')], 403);
        }
        if (in_array($action, $kitchenActions, true) && !$user->hasOrderTaskPermission('kitchen')) {
            return response()->json(['message' => $this->workflowMessage($request, 'Cần quyền bếp.', 'Kitchen permission is required.')], 403);
        }
        if (in_array($action, ['courier_received', 'start_delivery', 'courier_arrived', 'courier_fee_collected', 'request_receipt_code', 'verify_receipt_code', 'failed'], true)
            && !$user->hasOrderTaskPermission('courier') && !$user->hasOrderTaskPermission('dispatch')) {
            return response()->json(['message' => $this->workflowMessage($request, 'Cần quyền người giao hàng.', 'Courier permission is required.')], 403);
        }
        if (in_array($action, ['courier_arrived', 'courier_fee_collected', 'verify_receipt_code'], true) && !$user->hasOrderTaskPermission('courier')) {
            return response()->json(['message' => $this->workflowMessage($request, 'Chỉ người giao được phân công mới có quyền cập nhật đơn này.', 'Only the assigned courier can update this delivery.')], 403);
        }
        if ($action === 'failed' && trim((string) ($data['reason'] ?? '')) === '') {
            return response()->json(['message' => $this->workflowMessage($request, 'Cần nhập lý do khi xác nhận giao thất bại.', 'A reason is required for a failed delivery.')], 422);
        }
        if (in_array($action, ['reschedule', 'resolve_failure'], true)) {
            $reasonText = $action === 'reschedule' ? ($data['reason'] ?? '') : ($data['resolution_reason'] ?? '');
            if (strlen(trim((string) $reasonText)) < 3) return response()->json(['message' => $this->workflowMessage($request, 'Lý do phải có ít nhất 3 ký tự.', 'A reason of at least 3 characters is required.')], 422);
        }

        $actorId = (int) $user->user_id;
        $issuedCode = null;
        $verificationFailed = false;
        $result = DB::transaction(function () use ($deliveryId, $action, $data, $actorId, $user, $request, &$issuedCode, &$verificationFailed) {
            $delivery = Delivery::with('order.items', 'order.user', 'order.bill')->whereKey($deliveryId)->lockForUpdate()->firstOrFail();
            if ($action === 'resolve_failure' && $delivery->delivery_status === 'failed'
                && in_array($delivery->D_payment_status, ['refund_pending', 'refunded'], true)) {
                return response()->json(['status' => 'success', 'data' => $delivery]);
            }
            if ($delivery->D_payment_status !== 'paid' || $delivery->delivery_status === 'waiting_payment') {
                return response()->json(['message' => $this->workflowMessage($request, 'Cần xác nhận thanh toán thành công trước.', 'Payment must be confirmed first.')], 409);
            }

            $status = $delivery->delivery_status;
            $at = now();
            $isAssignedCourier = (int) $delivery->courier_user_id === $actorId;
            if (in_array($action, ['courier_arrived', 'courier_fee_collected', 'verify_receipt_code'], true) && !$isAssignedCourier) {
                return response()->json(['message' => $this->workflowMessage($request, 'Chỉ người giao được phân công mới có quyền cập nhật đơn này.', 'Only the assigned courier can update this delivery.')], 403);
            }
            $isCourierOnly = $user->hasOrderTaskPermission('courier') && !$user->hasOrderTaskPermission('dispatch');
            if (in_array($action, ['courier_received', 'start_delivery', 'courier_arrived', 'courier_fee_collected', 'request_receipt_code', 'verify_receipt_code', 'failed'], true) && $isCourierOnly && !$isAssignedCourier) {
                return response()->json(['message' => $this->workflowMessage($request, 'Chỉ người giao được phân công mới có quyền cập nhật đơn này.', 'Only the assigned courier can update this delivery.')], 403);
            }
            if ($action === 'start_delivery' && $status === 'shipping' && $delivery->delivery_started_at !== null) {
                return response()->json(['status' => 'success', 'data' => $delivery]);
            }

            if ($action === 'accept' && $status === 'awaiting_review') {
                $delivery->reviewed_at = $at;
                $delivery->delivery_status = 'scheduled';
            } elseif ($action === 'reject' && $status === 'awaiting_review') {
                $delivery->rejection_reason = $data['reason'] ?? null;
                $delivery->reviewed_at = $at;
                $delivery->delivery_status = 'cancelled';
                $delivery->D_payment_status = $this->recordAdminRejectionRefund($delivery->order, $actorId, $request);
                Stock::releaseReservationForOrder($delivery->order, 'admin_rejected_before_cooking', $actorId);
            } elseif ($action === 'prep_start' && $status === 'scheduled') {
                if ($delivery->preferred_delivery_time && $delivery->preparation_estimated_at === null) return response()->json(['message' => $this->workflowMessage($request, 'Cần có giờ chuẩn bị dự kiến cho đơn hẹn giờ.', 'A scheduled delivery needs an estimated preparation time.')], 409);
                if ($delivery->preparation_estimated_at && $at->lt($delivery->preparation_estimated_at)) return response()->json(['message' => $this->workflowMessage($request, 'Chưa tới giờ bắt đầu chuẩn bị dự kiến.', 'The estimated preparation window has not started.')], 422);
                Stock::consumeReservationForOrder($delivery->order, $actorId);
                $delivery->delivery_status = 'preparing';
                $delivery->preparation_started_at = $at;
                if (!$delivery->preferred_delivery_time) {
                    $prepMinutes = Delivery::preparationMinutesForOrder($delivery->order);
                    $delivery->ship_at = $at->copy()->addMinutes($prepMinutes);
                    $delivery->estimated_completion_at = $delivery->ship_at->copy()->addMinutes((int) ($delivery->estimated_duration_minutes ?? 0));
                }
            } elseif ($action === 'ready' && $status === 'preparing' && !$delivery->ready_at) {
                if ($delivery->preparation_started_at === null || $delivery->order->stock_deducted_at === null) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Bếp phải bắt đầu chuẩn bị và tiêu thụ nguyên liệu đã giữ trước khi xác nhận đơn sẵn sàng giao.', 'Kitchen must start preparation and consume the reserved ingredients before marking the delivery ready.')], 409);
                }
                $delivery->delivery_status = 'ready_for_pickup';
                $delivery->ready_at = $at;
            } elseif ($action === 'assign_courier' && $status === 'ready_for_pickup' && !$delivery->handoff_at) {
                $courier = User::whereKey($data['courier_user_id'])->where('role', 'staff')->firstOrFail();
                if (!$courier->hasOrderTaskPermission('courier') || $courier->isLocked()) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Nhân viên đã chọn không phải người giao đang hoạt động.', 'Selected staff member is not an active courier.')], 422);
                }
                $delivery->courier_user_id = $courier->user_id;
                $delivery->courier_assigned_at = $at;
            } elseif ($action === 'handoff' && $status === 'ready_for_pickup' && !$delivery->handoff_at) {
                $delivery->handoff_at = $at;
            } elseif ($action === 'courier_received' && $status === 'ready_for_pickup' && $delivery->handoff_at && $isAssignedCourier && !$delivery->courier_received_at) {
                $delivery->courier_received_at = $at;
            } elseif ($action === 'start_delivery' && $status === 'ready_for_pickup') {
                if ($delivery->ready_at === null || $delivery->preparation_started_at === null || $delivery->order->stock_deducted_at === null) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Món phải sẵn sàng và nguyên liệu đã được tiêu thụ trước khi bắt đầu giao.', 'Kitchen readiness and ingredient consumption are required before dispatch.')], 409);
                }
                if (!$delivery->courier_user_id) {
                    $courier = User::where('role', 'staff')->orderBy('user_id')->get()
                        ->first(fn (User $candidate) => !$candidate->isLocked() && $candidate->hasOrderTaskPermission('courier'));
                    if (!$courier) return response()->json(['message' => $this->workflowMessage($request, 'Chưa có shipper đang hoạt động để nhận đơn.', 'No active courier is available for this delivery.')], 409);
                    $delivery->courier_user_id = $courier->user_id;
                    $delivery->courier_assigned_at = $at;
                }
                $delivery->delivery_status = 'shipping';
                $delivery->delivery_started_at = $at;
                $delivery->handoff_at = $at;
            } elseif ($action === 'courier_arrived' && $status === 'shipping' && $isAssignedCourier && !$delivery->courier_arrived_at) {
                $delivery->courier_arrived_at = $at;
            } elseif ($action === 'courier_fee_collected' && $status === 'shipping' && $isAssignedCourier && $delivery->courier_arrived_at && (int) $delivery->shipping_fee > 0 && !$delivery->courier_fee_collected_at) {
                $delivery->courier_fee_collected_at = $at;
                $delivery->courier_fee_collected_by = $actorId;
            } elseif ($action === 'request_receipt_code' && in_array($status, ['shipping', 'awaiting_receipt_otp'], true) && $delivery->courier_user_id && $delivery->courier_arrived_at) {
                $receipt = DeliveryReceiptCode::where('delivery_id', $delivery->delivery_id)->lockForUpdate()->first();
                if ($receipt && $receipt->verified_at) return response()->json(['message' => $this->workflowMessage($request, 'Mã nhận hàng đã được xác minh.', 'Receipt was already verified.')], 409);
                if ($receipt && (int) $receipt->failed_attempts >= DeliveryReceiptCode::MAX_FAILED_ATTEMPTS) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Việc xác minh mã đang bị khóa; cần điều phối kiểm tra.', 'Receipt verification is locked. Dispatcher review is required.')], 409);
                }
                if ($receipt && $receipt->sent_at->gt($at->copy()->subSeconds(DeliveryReceiptCode::RESEND_COOLDOWN_SECONDS))) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Vui lòng chờ trước khi yêu cầu mã mới.', 'Please wait before requesting another code.')], 429);
                }
                $generation = ($receipt?->generation ?? 0) + 1;
                if ($receipt) {
                    $receipt->invalidated_at = $at;
                    $receipt->save();
                }
                $plainCode = (string) random_int(100000, 999999);
                $delivery->delivery_status = 'awaiting_receipt_otp';
                $receipt = DeliveryReceiptCode::updateOrCreate(
                    ['delivery_id' => $delivery->delivery_id],
                    [
                        'code_hash' => \Illuminate\Support\Facades\Hash::make($plainCode),
                        'generation' => $generation,
                        'failed_attempts' => (int) ($receipt?->failed_attempts ?? 0),
                        'sent_at' => $at,
                        'expires_at' => $at->copy()->addMinutes(DeliveryReceiptCode::TTL_MINUTES),
                        'invalidated_at' => null,
                        'verified_at' => null,
                        'last_actor_id' => $actorId,
                    ]
                );
                $issuedCode = ['customer' => $delivery->order->user, 'courier' => $delivery->courier, 'code' => $plainCode, 'delivery_id' => $delivery->delivery_id, 'generation' => $receipt->generation];
            } elseif ($action === 'verify_receipt_code' && $status === 'awaiting_receipt_otp' && $isAssignedCourier) {
                $receipt = DeliveryReceiptCode::where('delivery_id', $delivery->delivery_id)->lockForUpdate()->first();
                if (!$receipt || $receipt->invalidated_at || $receipt->verified_at) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Hiện không có mã nhận hàng còn hiệu lực.', 'No active receipt code is available.')], 409);
                }
                if ($receipt->expires_at->isPast()) {
                    $receipt->invalidated_at = $at;
                    $receipt->failed_attempts = min(255, $receipt->failed_attempts + 1);
                    $receipt->last_actor_id = $actorId;
                    $receipt->save();
                    $delivery->rejection_reason = $this->workflowMessage($request, 'Mã nhận hàng đã hết hạn; điều phối có thể gửi mã mới.', 'Receipt code expired; dispatch can issue a new code.');
                    $verificationFailed = true;
                } elseif (!\Illuminate\Support\Facades\Hash::check((string) $data['receipt_code'], $receipt->code_hash)) {
                    $receipt->failed_attempts = min(255, $receipt->failed_attempts + 1);
                    $receipt->last_actor_id = $actorId;
                    if ($receipt->failed_attempts >= DeliveryReceiptCode::MAX_FAILED_ATTEMPTS) {
                        $receipt->invalidated_at = $at;
                        $delivery->delivery_status = 'delivery_exception';
                        $delivery->rejection_reason = $this->workflowMessage($request, 'Đã vượt số lần thử mã xác nhận; cần điều phối kiểm tra.', 'Receipt verification limit reached; dispatcher review required.');
                    }
                    $receipt->save();
                    $verificationFailed = true;
                } else {
                    $receipt->verified_at = $at;
                    $receipt->last_actor_id = $actorId;
                    $receipt->save();
                    $delivery->delivery_status = 'awaiting_customer';
                }
            } elseif ($action === 'delivered' && $status === 'awaiting_customer') {
                if ($delivery->delivery_started_at === null || $delivery->courier_arrived_at === null) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Người giao phải bắt đầu giao và xác nhận đã đến trước khi hoàn tất.', 'The courier must start delivery and confirm arrival before completion.')], 409);
                }
                $receipt = DeliveryReceiptCode::where('delivery_id', $delivery->delivery_id)->whereNotNull('verified_at')->first();
                if (!$receipt) return response()->json(['message' => $this->workflowMessage($request, 'Cần xác minh mã nhận hàng của khách trước khi hoàn tất.', 'Customer receipt code must be verified before completion.')], 409);
                return response()->json(['message' => $this->workflowMessage($request, 'Khách cần xác nhận đã nhận hàng trên đơn của mình.', 'The customer must confirm receipt from their own order.')], 409);
            } elseif ($action === 'resume_delivery' && $status === 'delivery_exception') {
                if (!$delivery->courier_user_id) return response()->json(['message' => $this->workflowMessage($request, 'Cần phân công người giao trước khi tiếp tục giao hàng.', 'Assign a courier before resuming delivery.')], 409);
                $deliveryDay = ($delivery->delivery_started_at ?? $delivery->ready_at
                    ?? $delivery->preparation_started_at ?? $delivery->preparation_estimated_at
                    ?? $delivery->paid_at)?->toDateString();
                if (!$deliveryDay || $deliveryDay !== $at->toDateString()) {
                    return response()->json(['message' => $this->workflowMessage($request, 'Không thể tiếp tục giao đơn sang ngày khác. Hãy chốt giao thất bại và chọn cách hoàn tiền được phép.', 'This delivery cannot resume on a later day. Resolve it as failed and choose the approved refund outcome.')], 409);
                }
                $receipt = DeliveryReceiptCode::where('delivery_id', $delivery->delivery_id)->lockForUpdate()->first();
                if ($receipt) {
                    $receipt->failed_attempts = 0;
                    $receipt->invalidated_at = $at;
                    $receipt->verified_at = null;
                    $receipt->last_actor_id = $actorId;
                    $receipt->save();
                }
                $delivery->delivery_status = 'shipping';
                $delivery->rejection_reason = null;
                $delivery->courier_arrived_at = null;
            } elseif ($action === 'reschedule' && in_array($status, ['scheduled', 'preparing', 'ready_for_pickup', 'shipping'], true)) {
                $newEta = \Illuminate\Support\Carbon::parse($data['estimated_completion_at']);
                if ($newEta->lte($at)) return response()->json(['message' => $this->workflowMessage($request, 'Giờ giao dự tính mới phải ở tương lai.', 'The revised estimated delivery time must be in the future.')], 422);
                $oldPrep = $delivery->preparation_estimated_at;
                $oldEta = $delivery->estimated_completion_at;
                if ($status === 'scheduled') {
                    if (empty($data['preparation_estimated_at'])) return response()->json(['message' => $this->workflowMessage($request, 'Cần nhập giờ chuẩn bị dự tính mới trước khi bếp bắt đầu.', 'A revised preparation time is required before cooking starts.')], 422);
                    $newPrep = \Illuminate\Support\Carbon::parse($data['preparation_estimated_at']);
                    if ($newPrep->lt($at) || $newPrep->gte($newEta)) return response()->json(['message' => $this->workflowMessage($request, 'Giờ chuẩn bị dự tính mới phải từ hiện tại trở đi và trước giờ giao dự tính.', 'The revised preparation time must be now or later and before the estimated delivery time.')], 422);
                    $earliestEta = $newPrep->copy()
                        ->addMinutes((int) Delivery::preparationMinutesForOrder($delivery->order))
                        ->addMinutes((int) ($delivery->estimated_duration_minutes ?? 0));
                    if ($newEta->lt($earliestEta)) return response()->json(['message' => $this->workflowMessage($request, 'Giờ nhận dự tính phải đủ thời gian chuẩn bị và giao hàng.', 'The estimated arrival must allow the preparation and delivery durations.')], 422);
                    $delivery->preparation_estimated_at = $newPrep;
                    $delivery->cooking_at = $newPrep;
                    $delivery->ship_at = $newPrep->copy()->addMinutes((int) \App\Models\Delivery::preparationMinutesForOrder($delivery->order));
                }
                // Actual timestamps (started, ready, dispatched) remain untouched.
                $delivery->estimated_completion_at = $newEta;
                $data['reason'] = 'Reschedule: ' . trim($data['reason'])
                    . '; estimated prep ' . ($oldPrep?->toIso8601String() ?? '—') . ' -> '
                    . ($delivery->preparation_estimated_at?->toIso8601String() ?? 'unchanged')
                    . '; estimated delivery ' . ($oldEta?->toIso8601String() ?? '—') . ' -> ' . $newEta->toIso8601String();
            } elseif ($action === 'failed' && $status === 'shipping') {
                $delivery->delivery_status = 'failed';
                $delivery->rejection_reason = trim($data['reason']);
            } elseif ($action === 'resolve_failure' && in_array($status, ['delivery_exception', 'failed'], true)) {
                $delivery->D_payment_status = $this->recordDeliveryFailureRefund(
                    $delivery->order, $actorId, trim($data['resolution_reason']), $request
                );
                $delivery->delivery_status = 'failed';
                $delivery->rejection_reason = trim($data['resolution_reason']);
            } elseif ($action === 'cancel' && in_array($status, ['awaiting_review', 'scheduled', 'preparing', 'ready_for_pickup'], true)) {
                $cookingStarted = $delivery->order->stock_deducted_at !== null || $delivery->preparation_started_at !== null;
                if (!$cookingStarted) Stock::releaseReservationForOrder($delivery->order, 'admin_cancelled_before_cooking', $actorId);
                $delivery->delivery_status = $cookingStarted ? 'failed' : 'cancelled';
                $delivery->rejection_reason = trim((string) $data['reason']);
                $delivery->D_payment_status = $this->recordAdminRejectionRefund(
                    $delivery->order,
                    $actorId,
                    $request,
                    'Restaurant cancelled the paid delivery: ' . trim((string) $data['reason'])
                );
                $transfer = \App\Models\BookingDeliveryTransfer::where('order_id', $delivery->order_id)->lockForUpdate()->first();
                if ($transfer && $transfer->status === 'accepted') {
                    $transfer->status = 'cancelled';
                    $transfer->reviewed_by = $actorId;
                    $transfer->reviewed_at = $at;
                    $transfer->decision_reason = trim((string) $data['reason']);
                    $transfer->save();
                    BookingTable::where('order_id', $delivery->order_id)->update([
                        'booking_status' => 'cancelled', 'B_payment_status' => $delivery->D_payment_status,
                    ]);
                }
            } else {
                return response()->json(['message' => $this->workflowMessage($request, 'Thao tác không hợp lệ với trạng thái hiện tại.', 'Action is not valid for the current state.')], 409);
            }

            $delivery->save();
            $workflowEvent = OrderWorkflowEvent::create([
                'order_id' => $delivery->order_id,
                'target_type' => 'delivery',
                'target_id' => $delivery->delivery_id,
                'action' => $action,
                'from_state' => $status,
                'to_state' => $delivery->delivery_status,
                'reason' => $action === 'resolve_failure'
                    ? 'VNPay refund request: ' . trim($data['resolution_reason'])
                    : ($action === 'verify_receipt_code'
                        ? ($verificationFailed ? ($delivery->delivery_status === 'delivery_exception' ? 'receipt_locked' : 'receipt_incorrect') : 'receipt_verified')
                        : ($data['reason'] ?? null)),
                'actor_id' => $actorId,
                'created_at' => $at,
            ]);
            if (in_array($action, ['reschedule', 'start_delivery'], true) && $delivery->order->user) {
                app(\App\Services\UserNotificationService::class)->sendDeliveryScheduleUpdate(
                    $delivery->order->user, $delivery, $workflowEvent->workflow_event_id
                );
            }
            if ($action === 'prep_start' && $delivery->order->user) {
                app(\App\Services\UserNotificationService::class)->sendDeliveryPreparationStarted(
                    $delivery->order->user, $delivery, $workflowEvent->workflow_event_id
                );
            }
            if ($action === 'start_delivery' && $delivery->order->user) {
                app(\App\Services\UserNotificationService::class)->sendDeliveryInTransit(
                    $delivery->order->user, $delivery, $workflowEvent->workflow_event_id
                );
            }
            if ($action === 'resolve_failure' && $delivery->order->user) {
                app(\App\Services\UserNotificationService::class)->sendDeliveryResolutionUpdate(
                    $delivery->order->user, $workflowEvent->workflow_event_id, 'vnpay',
                    (string) $delivery->D_payment_status
                );
            }
            if ($verificationFailed) {
                return response()->json([
                    'message' => $this->workflowMessage($request, 'Không thể xác minh mã nhận hàng.', 'Receipt code could not be verified.'),
                    'exception' => $delivery->delivery_status === 'delivery_exception',
                    'verification' => ['verified' => false, 'failed_attempts' => (int) $receipt->failed_attempts, 'locked' => $delivery->delivery_status === 'delivery_exception'],
                    'data' => $delivery->fresh(),
                ], 422);
            }
            if ($action === 'verify_receipt_code') {
                return response()->json([
                    'status' => 'success',
                    'verification' => ['verified' => true],
                    'data' => $delivery->fresh(),
                ]);
            }
            return response()->json(['status' => 'success', 'data' => $delivery->fresh()]);
        });
        if ($issuedCode && $issuedCode['customer']) {
            app(\App\Services\UserNotificationService::class)->sendDeliveryReceiptCode(
                $issuedCode['customer'], $issuedCode['delivery_id'], $issuedCode['code'], $issuedCode['generation']
            );
        }
        if ($issuedCode && $issuedCode['courier']) {
            app(\App\Services\UserNotificationService::class)->sendDeliveryReceiptCodeToCourier(
                $issuedCode['courier'], $issuedCode['delivery_id'], $issuedCode['code'], $issuedCode['generation']
            );
        }
        return $result;
    }

    /** Record the food refund once. Courier fees are direct courier/customer payments and are excluded. */
    private function recordDeliveryFailureRefund(Order $order, int $actorId, string $reason, Request $request): string
    {
        $bill = $order->bill;
        $user = User::whereKey($order->user_id)->lockForUpdate()->firstOrFail();
        if (!$bill || strtolower((string) $bill->payment_method) !== 'vnpay') {
            throw \Illuminate\Validation\ValidationException::withMessages(['payment' => $this->workflowMessage($request, 'Chỉ đơn thanh toán VNPay được đưa vào luồng hoàn tiền; cần đối soát thủ công phương thức thanh toán cũ này.', 'Only VNPay orders can enter the refund workflow; reconcile this legacy payment manually.')]);
        }
        $amount = round((float) ($bill?->sale_off_total_price ?? $bill?->total_price ?? $order->subtotal_price), 2);
        $refund = RefundRequest::where('order_id', $order->order_id)->lockForUpdate()->first();
        if ($refund) {
            if (!str_starts_with((string) $refund->request_reason, 'Delivery failure resolution:')) {
                throw \Illuminate\Validation\ValidationException::withMessages(['refund' => $this->workflowMessage($request, 'Đơn hàng đã có yêu cầu hoàn tiền khác.', 'A different refund request already exists for this order.')]);
            }
            return in_array($refund->status, ['refunded', 'refund_received'], true) ? 'refunded' : 'refund_pending';
        }

        $refund = RefundRequest::create([
            'order_id' => $order->order_id,
            'user_id' => $user->user_id,
            'refund_method' => 'vnpay',
            'status' => 'pending',
            'amount' => $amount,
            'customer_cancelled' => false,
            'source_payment_method' => (string) $bill?->payment_method,
            'request_reason' => 'Delivery failure resolution: ' . $reason,
            'idempotency_key' => 'delivery-failure-refund:' . $order->order_id,
            'requested_by' => $actorId,
            'processed_by' => null,
            'requested_at' => now(),
        ]);
        return 'refund_pending';
    }

    private function workflowMessage(Request $request, string $vi, string $en): string
    {
        return PreferredLanguage::fromRequest($request) === 'en' ? $en : $vi;
    }
}
