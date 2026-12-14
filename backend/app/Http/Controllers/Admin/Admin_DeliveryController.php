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
    private const STATUSES = ['waiting_approval', 'scheduled', 'preparing', 'prepared', 'shipping', 'awaiting_customer', 'completed', 'rejected', 'cancelled', 'cancellation_pending'];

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
                ->orWhere(function ($refunded) {
                    $refunded->whereIn('delivery_status', ['rejected', 'cancelled'])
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
            $delivery->setAttribute('refund_request', \App\Models\RefundRequest::where('order_id', $delivery->order_id)->first(['refund_request_id', 'status']));
            // Transfer-payment rows are not part of the delivery workflow payload.
            // Loading an undefined `payments` relationship caused every delivery
            // page request to fail for orders that had a transfer record.
            $delivery->setAttribute('booking_transfer', BookingDeliveryTransfer::where('order_id', $delivery->order_id)->first());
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

    public function dispatchAllToCouriers(Request $request)
    {
        if (!$request->user()->hasOrderTaskPermission('dispatch')) abort(403);
        $published = 0;
        Delivery::where('delivery_status', 'prepared')
            ->where('D_payment_status', 'paid')
            ->whereNull('courier_user_id')
            ->whereNull('courier_dispatch_published_at')
            ->orderBy('ready_at')
            ->chunkById(100, function ($rows) use (&$published) {
                foreach ($rows as $row) {
                    $updated = Delivery::whereKey($row->delivery_id)
                        ->where('delivery_status', 'prepared')
                        ->whereNull('courier_user_id')
                        ->whereNull('courier_dispatch_published_at')
                        ->update(['courier_dispatch_published_at' => now()]);
                    $published += $updated;
                }
            }, 'delivery_id');
        return response()->json(['status' => 'success', 'published' => $published]);
    }

    public function dispatchQueue(Request $request)
    {
        if (!$request->user()->hasOrderTaskPermission('dispatch')) abort(403);

        $deliveries = Delivery::query()
            ->where('delivery_status', 'prepared')
            ->where('D_payment_status', 'paid')
            ->whereNull('courier_user_id')
            ->whereNull('courier_dispatch_published_at')
            ->with('order.bill', 'order.user', 'order.items.dish')
            ->orderBy('ready_at')
            ->orderBy('created_at')
            ->get();

        return response()->json(['data' => $deliveries]);
    }
}
