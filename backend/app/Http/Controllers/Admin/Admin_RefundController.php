<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\BookingTable;
use App\Models\Delivery;
use App\Models\OrderWorkflowEvent;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\User;
use App\Models\Stock;
use App\Services\UserNotificationService;
use App\Services\VnpayRefundService;
use App\Support\PreferredLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Admin_RefundController extends Controller
{
    public function approveCancellation(Request $request, int $refundId)
    {
        abort_unless($request->user()?->hasOrderTaskPermission('dispatch'), 403);
        $actorId = (int) $request->user()->getKey();
        $english = PreferredLanguage::fromRequest($request) === 'en';
        $refund = DB::transaction(function () use ($refundId, $actorId, $english) {
            $refund = RefundRequest::whereKey($refundId)->lockForUpdate()->firstOrFail();
            if (!$refund->customer_cancelled || $refund->status !== 'cancellation_pending') {
                throw ValidationException::withMessages(['refund' => $english ? 'This cancellation is no longer awaiting approval.' : 'Yêu cầu không còn chờ chấp nhận hủy.']);
            }
            $order = Order::with('bill')->whereKey($refund->order_id)->lockForUpdate()->firstOrFail();
            if ($order->stock_deducted_at) {
                throw ValidationException::withMessages(['order' => $english ? 'The order has started cooking and cannot be cancelled through this flow.' : 'Đơn đã bắt đầu nấu nên không thể chấp nhận hủy theo luồng này.']);
            }

            if ($order->order_type === 'delivery' || Delivery::where('order_id', $order->order_id)->exists()) {
                $delivery = Delivery::where('order_id', $order->order_id)->lockForUpdate()->firstOrFail();
                if ($delivery->delivery_status !== 'cancellation_pending') throw ValidationException::withMessages(['order' => $english ? 'The delivery status has changed.' : 'Trạng thái đơn ship đã thay đổi.']);
                $delivery->delivery_status = 'cancelled';
                $delivery->D_payment_status = 'refund_pending';
                $delivery->save();
            } else {
                $bookings = BookingTable::where('order_id', $order->order_id)->lockForUpdate()->get();
                if ($bookings->isEmpty() || $bookings->contains(fn ($booking) => $booking->booking_status !== 'cancellation_pending')) {
                    throw ValidationException::withMessages(['order' => $english ? 'The booking status has changed.' : 'Trạng thái đặt bàn đã thay đổi.']);
                }
                foreach ($bookings as $booking) {
                    $booking->booking_status = 'cancelled';
                    $booking->B_payment_status = 'refund_pending';
                    $booking->save();
                }
            }

            $refund->status = 'pending';
            $refund->processed_by = $actorId;
            $refund->save();
            Stock::releaseReservationForOrder($order, 'customer_cancellation_approved', $actorId);
            OrderWorkflowEvent::create([
                'order_id' => $order->order_id, 'target_type' => 'refund', 'target_id' => (string) $refund->refund_request_id,
                'action' => 'admin_approved_cancellation', 'from_state' => 'cancellation_pending', 'to_state' => 'cancelled',
                'actor_id' => $actorId, 'created_at' => now(),
            ]);
            $this->event($refund, 'admin_approved_cancellation', 'cancellation_pending', 'pending', $actorId);
            return $refund;
        });
        return response()->json(['data' => $refund, 'message' => $english
            ? 'Cancellation accepted. The refund is ready to be processed.'
            : 'Đã chấp nhận hủy đơn. Yêu cầu hoàn tiền được chuyển sang chờ xử lý.']);
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'bill_id' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{1,30}\z/'],
            'refund_request_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $rows = RefundRequest::with(['order:order_id,order_type', 'order.delivery:delivery_id,order_id', 'user:user_id,username'])
            ->where('refund_method', 'vnpay')
            ->where('status', '<>', 'cancellation_pending')
            ->when(!empty($filters['refund_request_id']), fn ($query) => $query->where('refund_request_id', $filters['refund_request_id']))
            ->when(!empty($filters['bill_id']), fn ($query) => $query->whereHas('order.bill', fn ($bill) => $bill->where('bill_id', 'like', '%' . $filters['bill_id'] . '%')))
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 WHEN 'processing' THEN 1 WHEN 'failed' THEN 2 WHEN 'refunded' THEN 3 ELSE 4 END")
            ->orderBy('requested_at')->paginate(25);
        $rows->getCollection()->transform(function (RefundRequest $refund) {
            $bill = Bill::where('order_id', $refund->order_id)->first();
            return [
                'refund_request_id' => $refund->refund_request_id, 'order_id' => $refund->order_id, 'bill_id' => $bill?->bill_id,
                'order_type' => $refund->order?->delivery ? 'delivery' : $refund->order?->order_type, 'customer' => $refund->user?->username,
                'refund_method' => $refund->refund_method, 'status' => $refund->status,
                'amount' => (float) $refund->amount, 'customer_cancelled' => $refund->customer_cancelled,
                'source_payment_method' => $refund->source_payment_method, 'request_reason' => $refund->request_reason,
                'bank_account_number' => $refund->bank_account_number, 'bank_name' => $refund->bank_name,
                'account_holder_name' => $refund->account_holder_name,
                'original_paid_at' => $bill?->vnp_paid_at,
                'original_txn_ref' => $bill?->vnp_txn_ref,
                'original_transaction_no' => $bill?->vnp_transaction_no,
                'payment_reference' => $refund->payment_reference, 'failure_reason' => $refund->failure_reason,
                'requested_at' => $refund->requested_at, 'processing_at' => $refund->processing_at,
                'refunded_at' => $refund->refunded_at, 'received_at' => $refund->received_at,
                'failed_at' => $refund->failed_at,
            ];
        });
        return response()->json(['data' => $rows]);
    }

    public function processing(Request $request, int $refundId)
    {
        $actorId = (int) $request->user()->getKey();
        $refund = DB::transaction(function () use ($refundId, $actorId) {
            $refund = RefundRequest::whereKey($refundId)->lockForUpdate()->firstOrFail();
            if ($refund->refund_method === 'vnpay' && $refund->status === 'processing') return $refund;
            if ($refund->refund_method !== 'vnpay' || !in_array($refund->status, ['pending', 'failed'], true)) {
                throw ValidationException::withMessages(['refund' => 'Yêu cầu này không thể chuyển sang đang xử lý.']);
            }
            $from = $refund->status;
            $refund->status = 'processing';
            $refund->processing_at = now();
            $refund->processed_by = $actorId;
            $refund->failure_reason = null;
            $refund->failed_at = null;
            $refund->save();
            $this->event($refund, 'admin_started_refund', $from, 'processing', $actorId);
            return $refund;
        });
        return response()->json(['data' => $refund, 'message' => PreferredLanguage::fromRequest($request) === 'en'
            ? 'Refund request marked as processing.' : 'Đã ghi nhận yêu cầu đang xử lý hoàn tiền.']);
    }

    public function complete(Request $request, int $refundId)
    {
        $refund = RefundRequest::findOrFail($refundId);
        if (app(\App\Services\AdminOrderRejectionService::class)->isRejection($refund)) {
            return app(\App\Services\SandboxRejectionCheckout::class)->start($request, $refund);
        }
        if ($refund->customer_cancelled && config('app.env') === 'local'
            && parse_url((string) config('vnpay.url'), PHP_URL_HOST) === 'sandbox.vnpayment.vn') {
            return app(\App\Services\SandboxRejectionCheckout::class)->startCancellation($request, $refund);
        }
        if ($refund->status === 'processing') {
            return response()->json([
                'code' => 'vnpay_refund_reconciliation_required',
                'message' => PreferredLanguage::fromRequest($request) === 'en'
                    ? 'A VNPay refund request has already been submitted but its result is unverified. Reconcile it with VNPay before sending another request.'
                    : 'Yêu cầu hoàn đã gửi nhưng chưa xác minh được kết quả. Hãy đối soát với VNPay trước khi gửi lại để tránh hoàn trùng.',
            ], 409);
        }
        $lock = \Illuminate\Support\Facades\Cache::lock('vnpay-refund-send:'.$refundId,60);
        if (!$lock->get()) return response()->json(['message'=>PreferredLanguage::fromRequest($request) === 'en'
            ? 'This VNPay refund is already being submitted.' : 'Yêu cầu hoàn VNPay này đang được gửi, vui lòng chờ kết quả.'],409);
        try { return $this->completeLocked($request,$refundId); }
        finally { $lock->release(); }
    }

    private function completeLocked(Request $request, int $refundId)
    {
        $actor = $request->user();
        $work = DB::transaction(function () use ($refundId, $actor) {
            $orderId = RefundRequest::whereKey($refundId)->value('order_id');
            Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
            $refund = RefundRequest::whereKey($refundId)->lockForUpdate()->firstOrFail();
            if ($refund->refund_method !== 'vnpay') {
                throw ValidationException::withMessages(['refund' => 'Chỉ hỗ trợ hoàn qua VNPay.']);
            }
            if (in_array($refund->status, ['refunded', 'refund_received'], true)) {
                return ['already_recorded' => true, 'refund' => $refund];
            }
            if (!in_array($refund->status, ['pending', 'processing', 'failed'], true)) {
                throw ValidationException::withMessages(['refund' => 'Yêu cầu này không thể gửi hoàn qua VNPay.']);
            }
            if ($refund->status !== 'processing') {
                $from = $refund->status;
                $refund->status = 'processing';
                $refund->processing_at ??= now();
                $refund->processed_by = $actor->getKey();
                $refund->failure_reason = null;
                $refund->failed_at = null;
                $refund->save();
                $this->event($refund, 'admin_started_vnpay_refund', $from, 'processing', (int) $actor->getKey());
            }
            $bill = Bill::where('order_id', $refund->order_id)->lockForUpdate()->first();
            if (!$bill || strtolower((string) $bill->payment_method) !== 'vnpay' || !$bill->payment_confirmed_at
                || !$bill->vnp_paid_at || !$bill->vnp_txn_ref || !$bill->vnp_transaction_no) {
                return ['configuration_error' => true, 'refund' => $refund];
            }
            return ['refund' => $refund, 'bill' => $bill];
        });

        if (!empty($work['already_recorded'])) {
            return response()->json(['data' => $work['refund'], 'message' => PreferredLanguage::fromRequest($request) === 'en'
                ? 'VNPay refund was already recorded.' : 'Khoản hoàn VNPay đã được ghi nhận trước đó.']);
        }
        if (!empty($work['configuration_error'])) {
            return response()->json([
                'code' => 'vnpay_refund_configuration_incomplete',
                'message' => PreferredLanguage::fromRequest($request) === 'en'
                    ? 'The paid VNPay transaction metadata is incomplete. The refund remains in processing for reconciliation.'
                    : 'Thiếu dữ liệu giao dịch VNPay gốc. Yêu cầu vẫn ở trạng thái đang xử lý để đối soát.',
            ], 503);
        }

        $providerResult = app(VnpayRefundService::class)->requestFullRefund(
            $work['bill'], $work['refund'], $actor, (string) $request->server('SERVER_ADDR', '')
        );
        if (!empty($providerResult['unavailable']) || (empty($providerResult['confirmed']) && empty($providerResult['rejected']))) {
            return response()->json([
                'code' => $providerResult['code'] ?? 'vnpay_refund_not_final',
                'message' => PreferredLanguage::fromRequest($request) === 'en'
                    ? 'VNPay has not provided a verified refund result. The request remains in processing; reconcile it with VNPay before retrying.'
                    : 'Chưa nhận được phản hồi hoàn tiền đã xác thực từ VNPay. Yêu cầu vẫn đang xử lý; cần đối soát với VNPay trước khi thử lại.',
            ], 503);
        }
        if (!empty($providerResult['rejected'])) {
            $refund = DB::transaction(function () use ($refundId, $providerResult, $actor) {
                $orderId = RefundRequest::whereKey($refundId)->value('order_id');
            Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
            $refund = RefundRequest::whereKey($refundId)->lockForUpdate()->firstOrFail();
                if ($refund->status !== 'processing') return $refund;
                $refund->status = 'failed';
                $refund->failure_reason = $providerResult['failure_reason'];
                $refund->failed_at = now();
                $refund->processed_by = $actor->getKey();
                $refund->payment_reference = $providerResult['provider_response_id'] ?: null;
                $refund->save();
                $this->event($refund, 'vnpay_rejected_refund', 'processing', 'failed', (int) $actor->getKey(), $refund->failure_reason);
                return $refund;
            });
            return response()->json(['data' => $refund, 'message' => PreferredLanguage::fromRequest($request) === 'en'
                ? 'VNPay rejected the refund request. No refund was recorded.' : 'VNPay đã từ chối yêu cầu hoàn. Hệ thống chưa ghi nhận đã hoàn.'], 422);
        }

        return $this->recordVerifiedRefund($refundId, $providerResult, $actor, $request);
    }

    /** Shared settlement after a verified gateway result (API or sandbox checkout). */
    public function recordVerifiedRefund(int $refundId, array $providerResult, User $actor, Request $request)
    {
        $result = DB::transaction(function () use ($refundId, $providerResult, $actor) {
            $orderId = RefundRequest::whereKey($refundId)->value('order_id');
            Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
            $refund = RefundRequest::whereKey($refundId)->lockForUpdate()->firstOrFail();
            if (in_array($refund->status, ['refunded', 'refund_received'], true)) return ['refund' => $refund, 'user' => null, 'bill' => null];
            if ($refund->status !== 'processing') throw ValidationException::withMessages(['refund' => 'Trạng thái yêu cầu đã thay đổi. Vui lòng tải lại hàng đợi.']);

            $order = Order::with('user.statistics')->whereKey($refund->order_id)->lockForUpdate()->firstOrFail();
            $bill = Bill::where('order_id', $refund->order_id)->lockForUpdate()->firstOrFail();
            $user = User::whereKey($refund->user_id)->lockForUpdate()->firstOrFail();
            $refund->status = 'refunded';
            $refund->payment_reference = $providerResult['provider_reference'] ?: $providerResult['provider_response_id'] ?: null;
            $refund->refunded_at = now();
            $refund->processed_by = $actor->getKey();
            $refund->failure_reason = null;
            $refund->save();
            app(\App\Services\AdminOrderRejectionService::class)->finalize($refund,(int) $actor->getKey());
            $this->markOrderRefunded($refund->order_id, (string) $order->order_type);
            $this->reverseEarnedBenefitsOnce($bill, $order, $user);
            if ($refund->customer_cancelled) $user->consumeCancelAttemptAfterRefund($refund->order_id);
            $eventReason = str_starts_with((string) ($providerResult['provider_reference'] ?? ''), 'SANDBOX-')
                ? 'VNPay sandbox checkout callback signature, merchant, amount, and success result were verified.'
                : 'VNPay API returned a valid signed accepted refund result.';
            $this->event($refund, 'vnpay_refund_recorded', 'processing', 'refunded', (int) $actor->getKey(), $eventReason);
            app(UserNotificationService::class)->sendRefundRecorded($user, $bill, $refund);
            return ['refund' => $refund, 'user' => $user, 'bill' => $bill];
        });

        if ($result['user'] && $result['bill'] && $result['user']->email
            && app(UserNotificationService::class)->isEnabled($result['user'], 'refund_update', 'email')) {
            $english = $result['user']->preferred_language === 'en';
            $amount = number_format((float) $result['refund']->amount, 0, '.', ',');
            $mailMessage = $english
                ? "VNPay confirmed a refund request for invoice {$result['bill']->bill_id} ({$amount} VND). Confirm receipt after the money reaches your account."
                : "VNPay đã xác nhận yêu cầu hoàn cho hóa đơn {$result['bill']->bill_id} ({$amount}đ). Hãy xác nhận đã nhận tiền sau khi tiền về tài khoản.";
            try { \Illuminate\Support\Facades\Mail::to($result['user']->email)->send(new \App\Mail\OrderNotificationMail($result['bill'], $mailMessage, $english ? 'en' : 'vi')); }
            catch (\Throwable $exception) { report(new \RuntimeException('VNPay refund update email could not be sent.')); }
        }

        $delivery = Delivery::where('order_id', $result['refund']->order_id)->exists();
        $orderType = $delivery ? 'delivery' : 'booking_table';
        $billId = (string) $result['bill']->bill_id;
        $username = (string) $result['user']->username;
        $english = PreferredLanguage::fromRequest($request) === 'en';
        $successMessage = $english
            ? 'Refund recorded for '.($delivery ? 'delivery order' : 'table booking').' '.$billId.' for customer '.$username.'.'
            : 'Đã hoàn tiền cho '.($delivery ? 'đơn ship' : 'đơn đặt bàn').' '.$billId.' của khách '.$username.'.';
        return response()->json(['data' => $result['refund'], 'refund_completed' => [
            'bill_id' => $billId, 'username' => $username, 'order_type' => $orderType,
            'message' => $successMessage,
        ], 'message' => $successMessage]);
    }

    public function fail(Request $request, int $refundId)
    {
        $data = $request->validate(['failure_reason' => 'required|string|min:3|max:500']);
        $actorId = (int) $request->user()->getKey();
        $refund = DB::transaction(function () use ($refundId, $data, $actorId) {
            $refund = RefundRequest::whereKey($refundId)->lockForUpdate()->firstOrFail();
            if ($refund->refund_method === 'vnpay' && $refund->status === 'failed') return $refund;
            if ($refund->refund_method !== 'vnpay' || $refund->status !== 'processing') {
                throw ValidationException::withMessages(['refund' => 'Chỉ yêu cầu đang xử lý mới có thể được đánh dấu thất bại.']);
            }
            $refund->status = 'failed';
            $refund->failure_reason = trim($data['failure_reason']);
            $refund->failed_at = now();
            $refund->processed_by = $actorId;
            $refund->save();
            $this->event($refund, 'admin_refund_failed', 'processing', 'failed', $actorId, $refund->failure_reason);
            return $refund;
        });
        return response()->json(['data' => $refund, 'message' => PreferredLanguage::fromRequest($request) === 'en'
            ? 'Refund handling failed; the request remains open for retry.' : 'Xử lý hoàn tiền thất bại; yêu cầu vẫn được giữ để xử lý lại.']);
    }

    private function reverseEarnedBenefitsOnce(Bill $bill, Order $order, User $user): void
    {
        if ($bill->payment_confirmed_at === null) return;
        $user->statistics?->revertOrder($order->order_type, (float) $bill->total_price);
    }

    private function markOrderRefunded(string $orderId, string $type): void
    {
        if ($type === 'delivery' || Delivery::where('order_id', $orderId)->exists()) {
            Delivery::where('order_id', $orderId)->update(['D_payment_status' => 'refunded']);
        }
        if ($type === 'booking_table') BookingTable::where('order_id', $orderId)->update(['B_payment_status' => 'refunded']);
    }

    private function event(RefundRequest $refund, string $action, string $from, string $to, int $actorId, ?string $reason = null): void
    {
        OrderWorkflowEvent::create([
            'order_id' => $refund->order_id, 'target_type' => 'refund', 'target_id' => (string) $refund->refund_request_id,
            'action' => $action, 'from_state' => $from, 'to_state' => $to, 'reason' => $reason,
            'actor_id' => $actorId, 'created_at' => now(),
        ]);
    }
}
