<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ParsesDateFilters;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\BookingDeliveryTransfer;
use Illuminate\Http\Request;

class Admin_DeliveryController extends Controller
{
    use ParsesDateFilters;

    /** 5 trạng thái đã thanh toán của đơn ship (không gồm waiting_payment). */
    private const STATUSES = ['awaiting_review', 'scheduled', 'preparing', 'ready_for_pickup', 'shipping', 'awaiting_receipt_otp', 'awaiting_customer', 'delivery_exception', 'completed', 'failed', 'cancelled'];

    /**
     * Query gốc: đơn ship đã thanh toán + các bộ lọc dùng chung cho danh sách và thống kê.
     * $withStatus = false khi tính thống kê (thẻ không chạy theo lọc trạng thái).
     */
    private function baseQuery(Request $request, bool $withStatus)
    {
        $request->validate([
            'bill_id' => ['nullable', 'string', 'regex:/\A[0-9]{1,10}\z/'],
            'user_id' => ['nullable', 'integer', 'between:1,9999', 'regex:/\A[0-9]{1,4}\z/'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $created = $this->parseDateFilter($request);

        $query = Delivery::whereIn('delivery_status', self::STATUSES)->where(function ($payment) {
            $payment->where('D_payment_status', 'paid')
                ->orWhere(function ($refundedFailure) {
                    $refundedFailure->whereIn('delivery_status', ['failed', 'cancelled'])
                        ->whereIn('D_payment_status', ['refund_pending', 'refunded']);
                });
        });

        // Ngày tạo đơn
        if (!empty($created['dates']) || !empty($created['month'])) {
            $this->applyDateFilter($query, 'created_at', $created);
        }

        if ($request->filled('bill_id')) {
            $billId = $request->bill_id;
            $pattern = '%' . $billId . '%';
            $query->where(function ($q) use ($pattern) {
                $q->where('order_id', 'like', $pattern)
                    ->orWhereHas('order.bill', fn ($bill) => $bill->where('bill_id', 'like', $pattern));
            });
        }

        if ($request->filled('user_id')) {
            $query->whereHas('order', fn ($q) => $q->where('user_id', $request->user_id));
        }

        if ($request->filled('payment_method')) {
            $method = $request->payment_method;
            $query->whereHas('order.bill', fn ($q) => $q->where('payment_method', $method));
        }

        if ($withStatus && $request->filled('status')) {
            $statuses = array_intersect(explode(',', $request->status), self::STATUSES);
            $query->whereIn('delivery_status', $statuses);
        }

        return $query;
    }

    public function index(Request $request)
    {

        try {
            $query = $this->baseQuery($request, true);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['code' => 'invalid_filter', 'message' => $e->getMessage()], 422);
        }

        $deliveries = $query
            ->with('order.user', 'order.items.dish', 'order.bill', 'courier:user_id,username')
            ->orderByDesc('created_at')
            ->paginate((int) $request->get('per_page', 25));

        $deliveries->getCollection()->each(function (Delivery $delivery) {
            $delivery->setAttribute('booking_transfer', BookingDeliveryTransfer::with('payments')
                ->where('order_id', $delivery->order_id)->first());
            $delivery->setAttribute('receipt_verified_at', \App\Models\DeliveryReceiptCode::where('delivery_id', $delivery->delivery_id)
                ->whereNotNull('verified_at')->value('verified_at'));
        });

        return response()->json([
            'data' => $deliveries->items(),
            'pagination' => [
                'total' => $deliveries->total(),
                'per_page' => $deliveries->perPage(),
                'current_page' => $deliveries->currentPage(),
                'last_page' => $deliveries->lastPage(),
            ],
        ]);
    }

    /**
     * Thống kê theo từng trạng thái, chạy theo bộ lọc ngày/mã/người dùng/phương thức
     * nhưng KHÔNG chạy theo bộ lọc trạng thái.
     */
    public function stats(Request $request)
    {

        try {
            $query = $this->baseQuery($request, false);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['code' => 'invalid_filter', 'message' => $e->getMessage()], 422);
        }

        $counts = $query
            ->selectRaw('delivery_status, COUNT(*) as total')
            ->groupBy('delivery_status')
            ->pluck('total', 'delivery_status');

        $data = ['total' => (int) $counts->sum()];
        foreach (self::STATUSES as $status) {
            $data[$status] = (int) ($counts[$status] ?? 0);
        }

        return response()->json(['data' => $data]);
    }
}
