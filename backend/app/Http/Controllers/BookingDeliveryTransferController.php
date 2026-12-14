<?php

namespace App\Http\Controllers;

use App\Models\BookingDeliveryTransfer;
use App\Models\BookingTable;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderWorkflowEvent;
use App\Support\PreferredLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingDeliveryTransferController extends Controller
{
    public function request(Request $request)
    {
        $data = $request->validate([
            'order_id' => 'required|string|exists:orders,order_id',
            'address' => 'required|string|max:500',
            'reason' => 'required|string|min:3|max:500',
            'destination_lat' => 'nullable|required_with:destination_lng|numeric|between:-90,90',
            'destination_lng' => 'nullable|required_with:destination_lat|numeric|between:-180,180',
        ]);
        $order = Order::with('items')->whereKey($data['order_id'])->firstOrFail();
        if ((int) $order->user_id !== (int) $request->user()->user_id) abort(403);
        if ($order->order_type !== 'booking_table') return response()->json(['message' => $this->localizedMessage($request, 'Chỉ có thể chuyển đơn đặt bàn sang giao hàng.', 'Only a booking order can be transferred.')], 422);

        return DB::transaction(function () use ($request, $order, $data) {
            $lockedOrder = Order::with('items')->whereKey($order->order_id)->lockForUpdate()->firstOrFail();
            $bookings = BookingTable::where('order_id', $lockedOrder->order_id)->orderBy('booking_id')->lockForUpdate()->get();
            $first = $bookings->first();
            if (!$first || $first->B_payment_status !== 'paid' || $lockedOrder->order_type !== 'booking_table') {
                throw ValidationException::withMessages(['order' => $this->localizedMessage($request, 'Cần có đặt bàn đã thanh toán để gửi yêu cầu chuyển giao.', 'A paid booking is required.')]);
            }
            if (Delivery::where('order_id', $lockedOrder->order_id)->exists()) {
                throw ValidationException::withMessages(['order' => $this->localizedMessage($request, 'Đơn này đã có yêu cầu chuyển sang giao.', 'A delivery transfer already exists.')]);
            }
            // Once staff confirms guest arrival, this booking can no longer be converted to delivery.
            $transferableStatuses = ['scheduled', 'preparing', 'prepared'];
            if ($bookings->isEmpty() || $bookings->contains(fn ($booking) => $booking->B_payment_status !== 'paid'
                || !in_array($booking->booking_status, $transferableStatuses, true))) {
                throw ValidationException::withMessages(['order' => $this->localizedMessage($request, 'Đơn đã ở trạng thái kết thúc hoặc không còn đủ điều kiện chuyển.', 'The booking is terminal or is no longer eligible for transfer.')]);
            }
            if ($bookings->pluck('booking_status')->unique()->count() !== 1) {
                throw ValidationException::withMessages(['order' => $this->localizedMessage($request, 'Các bàn trong đơn đang có trạng thái không đồng nhất.', 'The booking tables have inconsistent states.')]);
            }
            $arrivalDeadline = $bookings->map(fn ($booking) => $booking->startsAt()->setTimeFromTimeString((string) $booking->start_time))->min();
            if (now()->greaterThanOrEqualTo($arrivalDeadline)) {
                throw ValidationException::withMessages(['order' => $this->localizedMessage($request, 'Đã hết thời hạn yêu cầu chuyển đơn sang giao.', 'The delivery request window has expired.')]);
            }
            $existing = BookingDeliveryTransfer::where('order_id', $lockedOrder->order_id)->lockForUpdate()->first();
            if ($existing) return response()->json(['data' => $existing, 'message' => $this->localizedMessage($request, 'Đặt bàn này đã có yêu cầu chuyển sang giao.', 'A transfer request already exists for this booking.')], 409);

            try {
                $distanceService = app(\App\Services\DeliveryDistanceService::class);
                $route = isset($data['destination_lat'], $data['destination_lng'])
                    ? $distanceService->calculateForCoordinates(
                        (float) $data['destination_lat'],
                        (float) $data['destination_lng'],
                        PreferredLanguage::fromRequest($request)
                    )
                    : $distanceService->calculateForAddress(trim($data['address']));
            } catch (\Throwable $exception) {
                return response()->json(['message' => $this->localizedMessage($request, 'Không thể xác định tuyến giao hàng từ địa chỉ này. Vui lòng kiểm tra địa chỉ rồi thử lại.', 'The delivery route could not be determined for this address. Please check it and try again.')], 422);
            }
            $estimatedStart = $this->estimatedDeliveryStart($lockedOrder, $bookings->first(), now());
            $estimatedArrival = $estimatedStart->copy()->addMinutes((int) $route['duration_minutes']);
            $transfer = BookingDeliveryTransfer::create([
                'order_id' => $lockedOrder->order_id,
                'requested_by' => $request->user()->user_id,
                'status' => 'awaiting_dispatch',
                'address' => $route['address'] ?? trim($data['address']),
                'estimated_duration_minutes' => (int) $route['duration_minutes'],
                'distance_km' => (float) $route['distance_km'],
                'deadline_at' => $arrivalDeadline,
                'requested_at' => now(),
                'request_reason' => trim($data['reason']),
                'previous_booking_status' => $bookings->first()->booking_status,
                'destination_lat' => $route['lat'],
                'destination_lng' => $route['lng'],
                'estimated_delivery_start_at' => $estimatedStart,
                'estimated_arrival_at' => $estimatedArrival,
            ]);
            OrderWorkflowEvent::create([
                'order_id' => $lockedOrder->order_id, 'target_type' => 'booking_transfer',
                'target_id' => (string) $transfer->transfer_id, 'action' => 'customer_requested_delivery',
                'from_state' => $first->booking_status, 'to_state' => $transfer->status,
                'reason' => trim($data['reason']),
                'actor_id' => $request->user()->user_id, 'created_at' => now(),
            ]);
            foreach ($bookings as $booking) { $booking->booking_status = 'transfer_requested'; $booking->transfer_requested_at = now(); $booking->save(); }
            return response()->json(['data' => $transfer, 'message' => $this->localizedMessage($request, 'Đã gửi yêu cầu chuyển đơn.', 'Transfer request submitted.')]);
        });
    }

    public function review(Request $request, int $transferId)
    {
        if (!$request->user()->hasOrderTaskPermission('dispatch')) abort(403);
        $data = $request->validate(['action' => 'required|in:accept']);
        $ownerId = Order::whereIn('order_id', BookingDeliveryTransfer::whereKey($transferId)->select('order_id'))->value('user_id');
        if (!$ownerId) return response()->json(['message' => $this->localizedMessage($request, 'Không tìm thấy yêu cầu chuyển giao.', 'Transfer request not found.')], 404);

        return DB::transaction(function () use ($request, $transferId, $data, $ownerId) {
            $user = \App\Models\User::whereKey($ownerId)->lockForUpdate()->firstOrFail();
            $user->refreshWeeklyAttempts();
            $transfer = BookingDeliveryTransfer::whereKey($transferId)->lockForUpdate()->firstOrFail();
            $order = Order::whereKey($transfer->order_id)->lockForUpdate()->firstOrFail();
            $bookings = BookingTable::where('order_id', $order->order_id)->orderBy('booking_id')->lockForUpdate()->get();
            if ($transfer->status === 'accepted') return response()->json(['data' => $transfer, 'message' => $this->localizedMessage($request, 'Yêu cầu chuyển giao đã được nhận trước đó.', 'Transfer was already accepted.')]);
            if ($transfer->status !== 'awaiting_dispatch') {
                return response()->json(['message' => $this->localizedMessage($request, 'Yêu cầu chuyển giao không còn chờ điều phối xem xét.', 'Transfer is not awaiting dispatch review.')], 409);
            }
            if ($bookings->isEmpty() || $bookings->contains(fn ($booking) => $booking->booking_status !== 'transfer_requested')) {
                return response()->json(['message' => $this->localizedMessage($request, 'Đặt bàn không còn đủ điều kiện chuyển sang giao.', 'The booking is no longer eligible for transfer.')], 409);
            }
            if (!$transfer->estimated_delivery_start_at || !$transfer->estimated_arrival_at) {
                return response()->json(['message' => $this->localizedMessage($request, 'Thiếu thời gian giao dự kiến cho yêu cầu này.', 'Estimated delivery times are missing for this request.')], 409);
            }
            if ($transfer->deadline_at && now()->greaterThanOrEqualTo($transfer->deadline_at)) {
                return response()->json(['message' => $this->localizedMessage($request, 'Đã hết thời hạn chuyển đơn.', 'The transfer window has expired.')], 409);
            }

            $from = $transfer->status;
            $deliveryId = $order->order_id;
            $first = $bookings->first();
            // Accepting a transfer also accepts an awaiting booking into the scheduled delivery flow.
            if ($order->stock_deducted_at === null) {
                $plan = \App\Models\Stock::planOrder($order);
                try {
                    \App\Models\Stock::reserveForOrder($order, $plan['date'], (int) $request->user()->user_id);
                } catch (\App\Exceptions\StockUnavailableException $exception) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'ingredients' => \App\Models\Stock::shortagePayload(['out_of_stock' => $exception->issues])['message'],
                    ]);
                }
            }
            $bookingEnd = $bookings->map(fn ($booking) => $booking->startsAt()->setTimeFromTimeString((string) $booking->end_time))->max();
            $actualReadyAt = $bookings->max('ready_at');
            $estimatedDeliveryStart = $this->estimatedDeliveryStart($order, $first, now());
            $estimatedArrival = $estimatedDeliveryStart->copy()->addMinutes((int) $transfer->estimated_duration_minutes);
            $deliveryStatus = $actualReadyAt !== null ? 'prepared'
                : ($first->preparation_started_at !== null ? 'preparing' : 'scheduled');
            // Keep the paid order's booking origin and source rows for audit. The
            // Delivery relation is the operational source for delivery workflows.
            Delivery::create([
                'delivery_id' => $deliveryId,
                'order_id' => $order->order_id,
                'address' => $transfer->address,
                'distance_km' => $transfer->distance_km,
                'estimated_duration_minutes' => (int) ($transfer->estimated_duration_minutes ?? 0),
                // Booking transfers do not store or add the separately settled courier fee.
                'shipping_fee' => 0,
                'destination_lat' => $transfer->destination_lat,
                'destination_lng' => $transfer->destination_lng,
                'D_payment_status' => 'paid',
                'delivery_status' => $deliveryStatus,
                'paid_at' => $order->bill?->payment_confirmed_at,
                'preparation_estimated_at' => $first->preparation_estimated_at,
                'preparation_started_at' => $first->preparation_started_at,
                'prep_confirmed_at' => $first->prep_confirmed_at,
                'ready_at' => $actualReadyAt,
                'ship_at' => $estimatedDeliveryStart,
                'estimated_completion_at' => $estimatedArrival,
            ]);
            $transfer->estimated_delivery_start_at = $estimatedDeliveryStart;
            $transfer->estimated_arrival_at = $estimatedArrival;
            BookingTable::where('order_id', $order->order_id)->update(['booking_status' => 'converted_to_delivery']);
            $transfer->status = 'accepted';
            $transfer->reviewed_by = $request->user()->user_id;
            $transfer->reviewed_at = now();
            $transfer->estimated_delivery_start_at = $estimatedDeliveryStart;
            $transfer->estimated_arrival_at = $estimatedArrival;
            $transfer->save();
            OrderWorkflowEvent::create([
                'order_id' => $order->order_id, 'target_type' => 'booking_transfer', 'target_id' => (string) $transfer->transfer_id,
                'action' => 'transfer_accepted', 'from_state' => $from, 'to_state' => 'accepted',
                'reason' => 'Dispatcher accepted the customer delivery transfer request.',
                'actor_id' => $request->user()->user_id, 'created_at' => now(),
            ]);
            if ($order->user) {
                $notification = app(\App\Services\UserNotificationService::class);
                $english = $order->user->preferred_language === 'en';
                $notification->record($order->user, 'delivery_preparing', $english ? 'Booking transfer accepted' : 'Đã chấp nhận chuyển đơn', $english
                    ? "Your order {$order->order_id} was accepted as a delivery. Track it under Delivery orders."
                    : "Đơn {$order->order_id} đã được chấp nhận chuyển sang đặt ship. Theo dõi tại mục Đặt ship.", "booking-transfer-accepted:{$order->order_id}");
            }
            return response()->json(['data' => $transfer, 'delivery_id' => $deliveryId]);
        });
    }

    public function queue(Request $request)
    {
        if (!$request->user()->hasOrderTaskPermission('dispatch')) abort(403);
        $filters = $request->validate([
            'bill_id' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{1,30}\z/'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $rows = BookingDeliveryTransfer::with(['order.user', 'order.bill', 'requester'])
            ->where('status', 'awaiting_dispatch')
            ->when(!empty($filters['bill_id']), fn ($query) => $query->whereHas('order.bill', fn ($bill) => $bill->where('bill_id', 'like', '%' . $filters['bill_id'] . '%')))
            ->orderBy('requested_at')->paginate(25);
        return response()->json(['data' => $rows]);
    }

    private function localizedMessage(Request $request, string $vietnamese, string $english): string
    {
        return PreferredLanguage::fromRequest($request) === 'en' ? $english : $vietnamese;
    }

    private function estimatedDeliveryStart(Order $order, BookingTable $booking, \Carbon\CarbonInterface $reference): \Carbon\Carbon
    {
        $now = \Carbon\Carbon::instance($reference)->startOfMinute();
        if ($booking->ready_at) return $now;

        $preparationMinutes = Delivery::preparationMinutesForOrder($order);
        if ($booking->preparation_started_at) {
            $estimatedReady = $booking->preparation_started_at->copy()->addMinutes($preparationMinutes);
            return $estimatedReady->gt($now) ? $estimatedReady : $now;
        }

        $estimatedCookingStart = $booking->preparation_estimated_at
            ?? $booking->startsAt()->subMinutes($preparationMinutes);
        if ($estimatedCookingStart->lt($now)) $estimatedCookingStart = $now;
        return $estimatedCookingStart->copy()->addMinutes($preparationMinutes);
    }
}
