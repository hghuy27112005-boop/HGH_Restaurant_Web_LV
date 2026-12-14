<?php

namespace App\Services;

use App\Http\Controllers\Admin\Admin_RefundController;
use App\Models\{Order, Bill, RefundRequest, User};
use App\Support\PreferredLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The project's demo: a separate sandbox payment simulates the admin returning money. */
class SandboxRejectionCheckout
{
    public function assertConfigured(bool $english): void
    {
        if (parse_url((string) config('vnpay.url'), PHP_URL_HOST) !== 'sandbox.vnpayment.vn'
            || !config('vnpay.tmn_code') || !config('vnpay.hash_secret') || !config('vnpay.return_url')) {
            throw ValidationException::withMessages(['payment' => $english
                ? 'Configure the VNPay sandbox checkout before rejecting the order.'
                : 'Cần cấu hình trang thanh toán VNPay sandbox trước khi từ chối đơn.']);
        }
    }

    public function start(Request $request, RefundRequest $refund)
    {
        $english = PreferredLanguage::fromRequest($request) === 'en';
        $this->assertConfigured($english);
        return DB::transaction(function () use ($request, $refund, $english) {
            $order = Order::whereKey($refund->order_id)->lockForUpdate()->firstOrFail();
            $refund = RefundRequest::whereKey($refund->getKey())->lockForUpdate()->firstOrFail();
            abort_unless(app(AdminOrderRejectionService::class)->isRejection($refund), 409);
            if (in_array($refund->status, ['refunded', 'refund_received'], true)) {
                return response()->json(['payment_url' => $this->resultUrl($refund->getKey())]);
            }
            $rows = $order->delivery ? collect([$order->delivery]) : $order->bookings;
            // The original order stays awaiting approval until this separate checkout succeeds.
            $waiting = $rows->isNotEmpty() && $rows->every(fn ($row) => ($row->delivery_status ?? $row->booking_status) === 'waiting_approval');
            abort_unless($waiting && !$order->stock_deducted_at, 409);
            $cached = Cache::get('rejection-checkout:'.$refund->payment_reference);
            if ($cached && $cached['refund_id'] === $refund->getKey()) return response()->json(['payment_url' => $cached['url']]);
            $amount = (int) round((float) $refund->amount);
            if ($amount < 1000) throw ValidationException::withMessages(['payment' => $english ? 'The sandbox payment must be at least 1,000 VND.' : 'Khoản thanh toán sandbox phải từ 1.000đ trở lên.']);
            $reference = 'RJ'.$refund->getKey().'-'.Str::random(16);
            $bill = Bill::where('order_id', $refund->order_id)->firstOrFail();
            $fields = [
                'vnp_Version'=>'2.1.0', 'vnp_Command'=>'pay', 'vnp_TmnCode'=>config('vnpay.tmn_code'),
                'vnp_Amount'=>$amount * 100, 'vnp_CurrCode'=>'VND', 'vnp_TxnRef'=>$reference,
                'vnp_OrderInfo'=>'Hoan tien tu choi don '.$bill->bill_id, 'vnp_OrderType'=>'other',
                'vnp_Locale'=>$english ? 'en' : 'vn', 'vnp_ReturnUrl'=>config('vnpay.return_url'),
                'vnp_IpAddr'=>$request->ip(), 'vnp_CreateDate'=>now()->format('YmdHis'),
                'vnp_ExpireDate'=>now()->addMinutes(15)->format('YmdHis'),
            ];
            ksort($fields);
            $query = http_build_query($fields, '', '&', PHP_QUERY_RFC1738);
            $url = config('vnpay.url').'?'.$query.'&vnp_SecureHash='.hash_hmac('sha512', $query, config('vnpay.hash_secret'));
            Cache::put('rejection-checkout:'.$reference, ['refund_id'=>$refund->getKey(), 'actor_id'=>$request->user()->getKey(), 'amount'=>$amount * 100, 'url'=>$url], now()->addMinutes(15));
            $refund->status = 'processing';
            $refund->processing_at ??= now();
            $refund->payment_reference = $reference;
            $refund->failure_reason = null;
            $refund->save();
            return response()->json(['payment_url'=>$url]);
        });
    }

    /** Local demo cancellations use the same hosted VNPay checkout as new orders. */
    public function startCancellation(Request $request, RefundRequest $refund)
    {
        $english = PreferredLanguage::fromRequest($request) === 'en';
        $this->assertConfigured($english);
        return DB::transaction(function () use ($request, $refund, $english) {
            $order = Order::whereKey($refund->order_id)->lockForUpdate()->firstOrFail();
            $refund = RefundRequest::whereKey($refund->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($refund->customer_cancelled && $refund->refund_method === 'vnpay', 409);
            if (in_array($refund->status, ['refunded', 'refund_received'], true)) {
                return response()->json(['message' => $english ? 'This refund is already recorded.' : 'Khoản hoàn này đã được ghi nhận.'], 409);
            }
            $rows = $order->delivery ? collect([$order->delivery]) : $order->bookings;
            $approvedCancellation = $rows->isNotEmpty() && $rows->every(fn ($row) =>
                ($row->delivery_status ?? $row->booking_status) === 'cancelled'
                && ($row->D_payment_status ?? $row->B_payment_status) === 'refund_pending'
            );
            abort_unless($approvedCancellation && !$order->stock_deducted_at, 409);
            if (!in_array($refund->status, ['pending', 'failed', 'processing'], true)) abort(409);
            $cached = Cache::get('cancellation-checkout:'.$refund->payment_reference);
            if ($refund->status === 'processing' && str_starts_with((string) $refund->payment_reference, 'RF')
                && $cached && $cached['refund_id'] === $refund->getKey()) {
                return response()->json(['payment_url' => $cached['url']]);
            }
            // In local sandbox mode an older API attempt with no transaction reference
            // can be resumed through hosted checkout instead of remaining stuck.
            if ($refund->status === 'processing' && $refund->payment_reference !== null
                && !str_starts_with((string) $refund->payment_reference, 'RF')) abort(409);
            $bill = Bill::where('order_id', $refund->order_id)->firstOrFail();
            abort_unless(strtolower((string) $bill->payment_method) === 'vnpay' && $bill->payment_confirmed_at, 409);
            $amount = (int) round((float) $refund->amount);
            if ($amount < 1000) throw ValidationException::withMessages(['payment' => $english ? 'The sandbox payment must be at least 1,000 VND.' : 'Khoản thanh toán sandbox phải từ 1.000đ trở lên.']);
            $reference = 'RF'.$refund->getKey().'-'.Str::random(16);
            $fields = [
                'vnp_Version'=>'2.1.0', 'vnp_Command'=>'pay', 'vnp_TmnCode'=>config('vnpay.tmn_code'),
                'vnp_Amount'=>$amount * 100, 'vnp_CurrCode'=>'VND', 'vnp_TxnRef'=>$reference,
                'vnp_OrderInfo'=>'Hoan tien don '.$bill->bill_id, 'vnp_OrderType'=>'other',
                'vnp_Locale'=>$english ? 'en' : 'vn', 'vnp_ReturnUrl'=>config('vnpay.return_url'),
                'vnp_IpAddr'=>$request->ip(), 'vnp_CreateDate'=>now()->format('YmdHis'),
                'vnp_ExpireDate'=>now()->addMinutes(15)->format('YmdHis'),
            ];
            ksort($fields);
            $query = http_build_query($fields, '', '&', PHP_QUERY_RFC1738);
            $url = config('vnpay.url').'?'.$query.'&vnp_SecureHash='.hash_hmac('sha512', $query, config('vnpay.hash_secret'));
            Cache::put('cancellation-checkout:'.$reference, ['refund_id'=>$refund->getKey(), 'actor_id'=>$request->user()->getKey(), 'amount'=>$amount * 100, 'url'=>$url], now()->addMinutes(15));
            $refund->status = 'processing';
            $refund->processing_at ??= now();
            $refund->processed_by = $request->user()->getKey();
            $refund->payment_reference = $reference;
            $refund->failure_reason = null;
            $refund->failed_at = null;
            $refund->save();
            return response()->json(['payment_url'=>$url]);
        });
    }

    /** Signature and merchant are checked by VnpayController before calling this. */
    public function settle(Request $request, array $data): ?int
    {
        $this->assertConfigured(PreferredLanguage::fromRequest($request) === 'en');
        $reference = (string) ($data['vnp_TxnRef'] ?? '');
        $isCancellation = str_starts_with($reference, 'RF');
        $checkout = Cache::get(($isCancellation ? 'cancellation-checkout:' : 'rejection-checkout:').$reference);
        if (!$checkout || (string) $checkout['amount'] !== (string) ($data['vnp_Amount'] ?? '')) return null;
        return DB::transaction(function () use ($request, $data, $checkout, $reference, $isCancellation) {
            $orderId = RefundRequest::whereKey($checkout['refund_id'])->value('order_id');
            Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
            $refund = RefundRequest::whereKey($checkout['refund_id'])->lockForUpdate()->firstOrFail();
            if ($isCancellation ? !$refund->customer_cancelled : !app(AdminOrderRejectionService::class)->isRejection($refund)) return null;
            if (in_array($refund->status, ['refunded','refund_received'], true)) return $refund->getKey();
            if ($refund->payment_reference !== $reference) return null;
            if (($data['vnp_ResponseCode'] ?? '') !== '00' || ($data['vnp_TransactionStatus'] ?? '') !== '00') {
                $refund->status = 'failed';
                $refund->failed_at = now();
                $refund->save();
                Cache::forget(($isCancellation ? 'cancellation-checkout:' : 'rejection-checkout:').$reference);
                return $refund->getKey();
            }
            app(Admin_RefundController::class)->recordVerifiedRefund($refund->getKey(), [
                'provider_reference'=>'SANDBOX-'.($data['vnp_TransactionNo'] ?? $reference),
                'provider_response_id'=>$reference,
            ], User::findOrFail($checkout['actor_id']), $request);
            return $refund->getKey();
        });
    }

    public function result(Request $request, int $refundId)
    {
        abort_unless($request->user()->hasOrderTaskPermission('dispatch'), 403);
        $refund = RefundRequest::with('order.bill','user')->findOrFail($refundId);
        abort_unless(app(AdminOrderRejectionService::class)->isRejection($refund), 404);
        return response()->json(['status'=>$refund->status, 'bill_id'=>$refund->order->bill->bill_id,
            'username'=>$refund->user->username, 'order_type'=>$refund->order->delivery ? 'delivery' : 'booking_table']);
    }

    public function resultUrl(?int $refundId): string
    {
        return rtrim(config('app.frontend_url', 'http://localhost:5173'), '/').'/admin/rejection-result'.($refundId ? '?refund_id='.$refundId : '');
    }

    public function cancellationResultUrl(?int $refundId): string
    {
        return rtrim(config('app.frontend_url', 'http://localhost:5173'), '/').'/admin/orders/refunds'.($refundId ? '?refund_result='.$refundId : '');
    }
}
