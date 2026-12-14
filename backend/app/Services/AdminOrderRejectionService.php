<?php
namespace App\Services;

use App\Models\{Order,BookingTable,Delivery,Bill,RefundRequest,Stock,OrderWorkflowEvent};
use App\Support\PreferredLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Rejection is committed only after a verified sandbox checkout, never when merely queued. */
class AdminOrderRejectionService
{
    public const PREFIX = 'admin-rejection-vnpay:';

    public function reject(Request $request, string $orderId): \Illuminate\Http\JsonResponse
    {
        $english = PreferredLanguage::fromRequest($request) === 'en';
        app(SandboxRejectionCheckout::class)->assertConfigured($english);
        $work = DB::transaction(function () use ($request,$orderId,$english) {
            $order = Order::with('bill','user')->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $deliveries = Delivery::where('order_id',$orderId)->lockForUpdate()->get();
            $bookings = BookingTable::where('order_id',$orderId)->orderBy('booking_id')->lockForUpdate()->get();
            $refund = RefundRequest::where('order_id',$orderId)->lockForUpdate()->first();
            if ($refund && $this->isRejection($refund) && in_array($refund->status,['refunded','refund_received'],true)) return ['refund'=>$refund,'already'=>true];
            $rows = $deliveries->isNotEmpty() ? $deliveries : $bookings;
            $state = $deliveries->isNotEmpty() ? 'delivery_status' : 'booking_status';
            $payment = $deliveries->isNotEmpty() ? 'D_payment_status' : 'B_payment_status';
            if ($rows->isEmpty() || $rows->contains(fn ($row) => $row->$state !== 'waiting_approval' || $row->$payment !== 'paid') || $order->stock_deducted_at) {
                throw new HttpResponseException(response()->json(['message'=>$english ? 'Only paid orders awaiting approval can be rejected.' : 'Chỉ được từ chối đơn đã thanh toán và đang chờ duyệt.'],409));
            }
            if ($refund && !$this->isRejection($refund)) {
                throw new HttpResponseException(response()->json(['message'=>$english ? 'The refund is already being processed. Reconcile the existing request before retrying.' : 'Yêu cầu hoàn tiền đang được xử lý. Cần đối soát yêu cầu hiện có trước khi thử lại.'],409));
            }
            $bill = $order->bill;
            if (!$bill || strtolower((string) $bill->payment_method) !== 'vnpay' || !$bill->payment_confirmed_at) {
                throw ValidationException::withMessages(['payment'=>$english ? 'The original paid VNPay transaction metadata is incomplete.' : 'Thiếu dữ liệu giao dịch VNPay đã thanh toán để gửi hoàn tiền.']);
            }
            if (!$refund) $refund = RefundRequest::create([
                'order_id'=>$orderId,'user_id'=>$order->user_id,'refund_method'=>'vnpay','status'=>'pending',
                'amount'=>$bill->sale_off_total_price ?? $bill->total_price,'customer_cancelled'=>false,'source_payment_method'=>'vnpay',
                'request_reason'=>$request->input('reason') ?: ($english ? 'Restaurant rejected the order.' : 'Nhà hàng từ chối đơn.'),
                'idempotency_key'=>self::PREFIX.$orderId,'requested_by'=>$request->user()->getKey(),'requested_at'=>now(),
            ]);
            return ['refund'=>$refund,'already'=>false];
        });
        if (!$work['already']) return app(SandboxRejectionCheckout::class)->start($request, $work['refund']);
        $refund = $work['refund']->fresh();
        if (!in_array($refund->status,['refunded','refund_received'],true)) throw new \LogicException('A rejection cannot complete before its refund.');
        $order = Order::with('bill','user')->findOrFail($orderId);
        $isDelivery = Delivery::where('order_id',$orderId)->exists();
        $type = $isDelivery ? ($english ? 'delivery' : 'ship') : ($english ? 'table booking' : 'đặt bàn');
        $code = (string) $order->bill->bill_id;
        $username = $order->user->username;
        return response()->json(['rejection_completed'=>true,'bill_id'=>$code,'username'=>$username,'order_type'=>$isDelivery ? 'delivery' : 'booking_table',
            'message'=>$english ? "Completed rejection of {$type} order {$code} for customer {$username}." : "Đã hoàn tất từ chối đơn {$type} {$code} của khách {$username}"]);
    }

    public function isRejection(RefundRequest $refund): bool
    {
        return !$refund->customer_cancelled && str_starts_with((string) $refund->idempotency_key,self::PREFIX);
    }

    public function assertNotProcessing(string $orderId, string $language): void
    {
        if (RefundRequest::where('order_id',$orderId)->where('idempotency_key',self::PREFIX.$orderId)->whereIn('status',['pending','processing','failed'])->exists()) {
            throw new HttpResponseException(response()->json(['message'=>$language === 'en' ? 'This order is awaiting refund resolution for rejection.' : 'Đơn đang chờ xử lý hoàn tiền để từ chối, chưa thể nhận hoặc xử lý tiếp.'],409));
        }
    }

    /** Called in the same DB transaction that records the verified refund. */
    public function finalize(RefundRequest $refund, int $actorId): void
    {
        if (!$this->isRejection($refund)) return;
        $order = Order::whereKey($refund->order_id)->lockForUpdate()->firstOrFail();
        if ($order->stock_deducted_at) throw new \LogicException('A rejected order cannot have started cooking.');
        $deliveries = Delivery::where('order_id',$refund->order_id)->lockForUpdate()->get();
        $bookings = BookingTable::where('order_id',$refund->order_id)->orderBy('booking_id')->lockForUpdate()->get();
        foreach ($deliveries as $row) { $row->delivery_status='rejected'; $row->D_payment_status='refunded'; $row->rejection_reason=$refund->request_reason; $row->reviewed_at=now(); $row->save(); }
        foreach ($deliveries->isEmpty() ? $bookings : [] as $row) { $row->booking_status='rejected'; $row->B_payment_status='refunded'; $row->reviewed_at=now(); $row->save(); }
        Stock::releaseReservationForOrder($order,'admin_rejected_after_vnpay_refund',$actorId);
        OrderWorkflowEvent::create(['order_id'=>$order->order_id,'target_type'=>$deliveries->isNotEmpty() ? 'delivery' : 'booking',
            'target_id'=>$deliveries->first()?->delivery_id ?? $order->order_id,'action'=>'reject','from_state'=>'waiting_approval','to_state'=>'rejected',
            'reason'=>$refund->request_reason,'actor_id'=>$actorId,'created_at'=>now()]);
    }
}
