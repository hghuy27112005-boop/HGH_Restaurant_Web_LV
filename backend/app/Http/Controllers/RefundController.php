<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\BookingDeliveryTransfer;
use App\Models\BookingTable;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderWorkflowEvent;
use App\Models\RefundRequest;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\PreferredLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RefundController extends Controller
{
    public function mine(Request $request)
    {
        $refunds = RefundRequest::where('user_id', $request->user()->getKey())
            ->where('refund_method', 'vnpay')->with(['order:order_id,order_type', 'order.bill:bill_id,order_id', 'order.delivery:delivery_id,order_id'])
            ->orderByDesc('refund_request_id')->paginate(20);
        $refunds->getCollection()->each(function (RefundRequest $refund) {
            if ($refund->order?->delivery) $refund->order->setAttribute('order_type', 'delivery');
        });
        return response()->json(['data' => $refunds]);
    }

    public function requestCancellation(Request $request, string $orderId)
    {
        $english = PreferredLanguage::fromRequest($request) === 'en';
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'request_reason' => 'required|string|min:3|max:500',
            'bank_account_number' => 'required|string|min:5|max:40',
            'bank_name' => 'required|string|min:2|max:120',
            'account_holder_name' => 'required|string|min:2|max:120',
        ], $english ? [
            'required'=>'Please enter :attribute.', 'string'=>':attribute must be text.',
            'min.string'=>':attribute must contain at least :min characters.', 'max.string'=>':attribute must not exceed :max characters.',
        ] : [
            'required'=>'Vui lòng nhập :attribute.', 'string'=>':attribute phải là văn bản.',
            'min.string'=>':attribute phải có ít nhất :min ký tự.', 'max.string'=>':attribute không được vượt quá :max ký tự.',
        ], $english ? [
            'request_reason'=>'the request reason', 'bank_account_number'=>'the refund bank account number',
            'bank_name'=>'the bank name', 'account_holder_name'=>'the account holder name',
        ] : [
            'request_reason'=>'lý do / ghi chú yêu cầu', 'bank_account_number'=>'số tài khoản nhận hoàn',
            'bank_name'=>'ngân hàng', 'account_holder_name'=>'tên chủ tài khoản',
        ]);
        if ($validator->fails()) return response()->json(['message'=>$validator->errors()->first(), 'errors'=>$validator->errors()], 422);
        $data = $validator->validated();
        $actorId = (int) $request->user()->getKey();

        try {
            $refund = DB::transaction(function () use ($orderId, $actorId, $data, $request) {
                $order = Order::with(['bill', 'items', 'user'])->whereKey($orderId)->lockForUpdate()->firstOrFail();
                if ((int) $order->user_id !== $actorId) abort(403);
                $existing = RefundRequest::where('order_id', $orderId)->lockForUpdate()->first();
                if ($existing) return $existing;
                $user = User::whereKey($actorId)->lockForUpdate()->firstOrFail();
                $bill = Bill::where('order_id', $orderId)->lockForUpdate()->first();
                if (!$bill || $bill->payment_method !== 'vnpay' || !$bill->payment_confirmed_at) {
                    throw ValidationException::withMessages(['order' => 'Chỉ đơn đã thanh toán qua VNPay mới đủ điều kiện yêu cầu hoàn tiền.']);
                }

                $delivery = $order->order_type === 'delivery'
                    ? Delivery::where('order_id', $orderId)->lockForUpdate()->first()
                    : null;
                $bookings = $order->order_type === 'booking_table'
                    ? BookingTable::where('order_id', $orderId)->orderBy('booking_id')->lockForUpdate()->get()
                    : collect();
                $transfer = $order->order_type === 'booking_table'
                    ? BookingDeliveryTransfer::where('order_id', $orderId)->lockForUpdate()->first()
                    : null;
                $linkedDelivery = $transfer?->status === 'accepted'
                    ? Delivery::where('order_id', $orderId)->lockForUpdate()->first()
                    : null;

                $paymentStatus = $linkedDelivery?->D_payment_status ?? $delivery?->D_payment_status ?? $bookings->first()?->B_payment_status;
                $physicalStatus = $linkedDelivery?->delivery_status ?? $delivery?->delivery_status ?? $bookings->first()?->booking_status;
                $eligibleStates = $order->order_type === 'delivery'
                    ? ['waiting_approval', 'scheduled']
                    : ($linkedDelivery ? ['waiting_approval', 'scheduled'] : ['waiting_approval', 'scheduled', 'transfer_requested']);
                if ($paymentStatus !== 'paid' || !in_array($physicalStatus, $eligibleStates, true)) {
                    throw ValidationException::withMessages(['order' => 'Đơn không ở trạng thái có thể yêu cầu hủy và hoàn tiền.']);
                }
                if ($order->stock_deducted_at || $delivery?->preparation_started_at || $linkedDelivery?->preparation_started_at
                    || $bookings->contains(fn ($booking) => $booking->preparation_started_at || $booking->guest_arrived_at)) {
                    throw ValidationException::withMessages(['order' => 'Bếp đã bắt đầu chuẩn bị hoặc khách đã được admin xác nhận đến; không thể hủy theo luồng thông thường.']);
                }

                $user->refreshWeeklyAttempts();
                if ($blocked = $user->cancelBlockedReason($orderId)) {
                    throw ValidationException::withMessages(['refund' => $blocked['message']]);
                }
                $anotherPending = RefundRequest::where('user_id', $actorId)->where('customer_cancelled', true)
                    ->whereIn('status', ['cancellation_pending', 'pending', 'processing', 'refunded'])->exists();
                if ($anotherPending) {
                    throw ValidationException::withMessages(['refund' => 'Bạn đang có yêu cầu hoàn tiền khác cần hoàn tất trước.']);
                }

                $now = now();
                $refund = RefundRequest::create([
                    'order_id' => $orderId, 'user_id' => $actorId, 'refund_method' => 'vnpay', 'status' => 'cancellation_pending',
                    'amount' => round((float) ($bill->sale_off_total_price ?? $bill->total_price), 2),
                    'customer_cancelled' => true, 'source_payment_method' => 'vnpay',
                    'request_reason' => trim((string) ($data['request_reason'] ?? '')) ?: null,
                    'bank_account_number' => trim($data['bank_account_number']),
                    'bank_name' => trim($data['bank_name']),
                    'account_holder_name' => trim($data['account_holder_name']),
                    'idempotency_key' => 'refund-request:' . $orderId, 'requested_by' => $actorId, 'requested_at' => $now,
                ]);

                $user->refund_pending_order_id = $orderId;
                $user->refund_pending_until = $now->copy()->addDays(30);
                $user->save();
                if ($delivery) {
                    $delivery->delivery_status = 'cancellation_pending';
                    $delivery->save();
                }
                // Once a transfer is accepted, the booking rows are historical
                // audit data. Cancellation must change only the active Delivery.
                if ($bookings->isNotEmpty() && !$linkedDelivery) {
                    foreach ($bookings as $booking) {
                        $booking->booking_status = 'cancellation_pending';
                        $booking->save();
                    }
                }
                if ($linkedDelivery) {
                    $linkedDelivery->delivery_status = 'cancellation_pending';
                    $linkedDelivery->save();
                }
                if ($transfer && $transfer->status === 'awaiting_dispatch') {
                    $from = $transfer->status;
                    $transfer->status = 'cancelled';
                    $transfer->reviewed_by = $actorId;
                    $transfer->reviewed_at = $now;
                    $transfer->decision_reason = 'Customer cancelled the booking.';
                    $transfer->save();
                    OrderWorkflowEvent::create([
                        'order_id' => $orderId, 'target_type' => 'booking_transfer', 'target_id' => (string) $transfer->transfer_id,
                        'action' => 'transfer_cancelled_with_booking', 'from_state' => $from, 'to_state' => 'cancelled',
                        'reason' => 'Customer cancelled the booking.', 'actor_id' => $actorId, 'created_at' => $now,
                    ]);
                }
                OrderWorkflowEvent::create([
                    'order_id' => $orderId, 'target_type' => 'order', 'target_id' => $orderId,
                    'action' => 'customer_requested_cancellation', 'from_state' => $physicalStatus, 'to_state' => 'cancellation_pending',
                    'reason' => $refund->request_reason, 'actor_id' => $actorId, 'created_at' => $now,
                ]);
                $admins = User::query()->get()->filter(fn (User $candidate) => $candidate->hasOrderTaskPermission('dispatch'));
                $billCode = (string) ($order->bill?->bill_id ?? $orderId);
                foreach ($admins as $admin) {
                    $english = $admin->preferred_language === 'en';
                    UserNotification::firstOrCreate(
                        ['event_key' => "customer-cancellation-request:{$orderId}:{$admin->user_id}"],
                        [
                            'user_id' => $admin->user_id,
                            'type' => 'cancellation_request',
                            'title' => $english ? 'Order cancellation requested' : 'Khách yêu cầu hủy đơn',
                            'message' => json_encode([
                                'kind' => 'cancellation_request',
                                'order_type' => ($delivery || $linkedDelivery) ? 'delivery' : $order->order_type,
                                'bill_id' => $billCode,
                                'username' => (string) $order->user->username,
                            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                        ]
                    );
                }
                return $refund;
            });
            $message = PreferredLanguage::fromRequest($request) === 'en'
                ? 'Your cancellation request was sent and is awaiting restaurant approval.'
                : 'Yêu cầu hủy đơn đã được gửi và đang chờ nhà hàng chấp nhận.';
            return response()->json(['data' => $refund, 'message' => $message]);
        } catch (ValidationException $exception) {
            return response()->json(['message' => $exception->validator->errors()->first(), 'errors' => $exception->errors()], 422);
        }
    }

    public function confirmReceived(Request $request, int $refundId)
    {
        $userId = (int) $request->user()->getKey();
        $refund = DB::transaction(function () use ($refundId, $userId, $request) {
            $refund = RefundRequest::whereKey($refundId)->lockForUpdate()->firstOrFail();
            if ((int) $refund->user_id !== $userId) abort(403);
            if ($refund->status === 'refund_received') return $refund;
            if ($refund->refund_method !== 'vnpay' || $refund->status !== 'refunded') {
                throw ValidationException::withMessages(['refund' => PreferredLanguage::fromRequest($request) === 'en'
                    ? 'You can confirm receipt only after the refund has been recorded.'
                    : 'Bạn chỉ có thể xác nhận đã nhận hoàn sau khi nhà hàng ghi nhận hoàn tiền.']);
            }
            $now = now();
            $refund->status = 'refund_received';
            $refund->received_at = $now;
            $refund->completed_at = $now;
            $refund->save();
            User::whereKey($userId)->where('refund_pending_order_id', $refund->order_id)
                ->update(['refund_pending_order_id' => null, 'refund_pending_until' => null]);
            OrderWorkflowEvent::create([
                'order_id' => $refund->order_id, 'target_type' => 'refund', 'target_id' => (string) $refund->refund_request_id,
                'action' => 'customer_confirmed_refund_received', 'from_state' => 'refunded', 'to_state' => 'refund_received',
                'actor_id' => $userId, 'created_at' => $now,
            ]);
            return $refund;
        });
        $message = PreferredLanguage::fromRequest($request) === 'en'
            ? 'Your refund receipt confirmation was recorded.'
            : 'Đã ghi nhận xác nhận nhận hoàn tiền.';
        return response()->json(['data' => $refund, 'message' => $message]);
    }
}
