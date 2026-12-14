<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Delivery;
use App\Models\Bill;
use App\Models\BookingDeliveryTransfer;
use App\Support\PreferredLanguage;

class DeliveryController extends Controller
{
    /**
     * Preview khoảng cách/thời gian/phí ship dựa trên địa chỉ khách nhập,
     * gọi trước khi xác nhận đặt hàng để hiển thị cho khách xem trước.
     */
    public function previewShipping(Request $request, \App\Services\DeliveryDistanceService $distanceService)
    {
        $request->validate([
            'address' => 'required|string|max:500',
            'preferred_delivery_time' => 'nullable|date_format:H:i',
            'portion_count' => 'nullable|integer|min:0|max:1000',
        ]);

        try {
            $result = $distanceService->calculateForAddress($request->address);
            $result['schedule'] = Delivery::previewSchedule(
                (int) $result['duration_minutes'],
                $request->input('preferred_delivery_time'),
                null,
                Delivery::preparationMinutesForPortions((int) $request->input('portion_count', 0))
            );

            return response()->json([
                'data' => $result,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'code' => 'delivery_route_unavailable',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Preview khoảng cách/thời gian/phí ship dựa trên toạ độ GPS thật của khách (lấy
     * qua Geolocation API của trình duyệt) — chính xác hơn nhập địa chỉ bằng tay.
     */
    public function previewShippingByCoordinates(Request $request, \App\Services\DeliveryDistanceService $distanceService)
    {
        $request->validate([
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
            'preferred_delivery_time' => 'nullable|date_format:H:i',
            'portion_count' => 'nullable|integer|min:0|max:1000',
        ]);

        try {
            $result = $distanceService->calculateForCoordinates(
                (float) $request->lat,
                (float) $request->lng,
                PreferredLanguage::fromRequest($request)
            );
            $result['schedule'] = Delivery::previewSchedule(
                (int) $result['duration_minutes'],
                $request->input('preferred_delivery_time'),
                null,
                Delivery::preparationMinutesForPortions((int) $request->input('portion_count', 0))
            );

            return response()->json([
                'data' => $result,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'code' => 'delivery_route_unavailable',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Chỉ tính lại lịch nấu/giao theo giờ hẹn, dùng khi khách đổi giờ hẹn mà địa chỉ
     * không đổi (không cần tính lại khoảng cách).
     */
    public function previewSchedule(Request $request)
    {
        $request->validate([
            'duration_minutes' => 'required|integer|min:0|max:600',
            'preferred_delivery_time' => 'nullable|date_format:H:i',
            'portion_count' => 'nullable|integer|min:0|max:1000',
        ]);

        $schedule = Delivery::previewSchedule(
            (int) $request->input('duration_minutes'),
            $request->input('preferred_delivery_time'),
            null,
            Delivery::preparationMinutesForPortions((int) $request->input('portion_count', 0))
        );

        return response()->json([
            'data' => $schedule,
        ]);
    }

    /**
     * Preview khi SỬA đơn ship đã thanh toán: tính lại khoảng cách/thời gian/phí ship theo địa chỉ (hoặc toạ độ GPS)
     * mới và lịch nấu/giao theo giờ hẹn mới, kèm "giờ tới sớm nhất" theo quy tắc sửa đơn. Không trừ lượt sửa.
     */
    public function previewModify(Request $request, Delivery $delivery, \App\Services\DeliveryDistanceService $distanceService)
    {
        $validated = $request->validate([
            'address' => 'required_without_all:lat,lng|nullable|string|max:500',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'preferred_delivery_time' => 'nullable|date_format:H:i',
        ]);

        $order = $delivery->order;
        if (!$order || $order->user_id !== $request->user()->user_id) {
            return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en' ? 'You are not authorized to access this order.' : 'Bạn không có quyền truy cập đơn hàng này.'], 403);
        }

        if ($error = $this->modifyWindowError($delivery)) {
            return response()->json(['message' => $error], 400);
        }

        $bookingTransfer = $this->acceptedBookingTransfer($delivery);
        if ($bookingTransfer && array_key_exists('preferred_delivery_time', $validated)
            && $validated['preferred_delivery_time'] !== $delivery->preferred_delivery_time) {
            return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en'
                ? 'The delivery time for a transferred booking cannot be changed.'
                : 'Không thể thay đổi giờ giao của đơn đặt bàn đã chuyển sang đặt ship.'], 422);
        }

        try {
            $result = $this->resolveShipping(
                $distanceService,
                $validated,
                PreferredLanguage::fromRequest($request)
            );
        } catch (\RuntimeException $e) {
            return response()->json(['code' => 'delivery_route_unavailable', 'message' => $e->getMessage()], 422);
        }

        if ($bookingTransfer) {
            $shipAt = $delivery->ship_at;
            $arrivalAt = $shipAt?->copy()->addMinutes((int) $result['duration_minutes']);
            $result['schedule'] = [
                'cooking_at' => ($delivery->preparation_estimated_at ?? $delivery->preparation_started_at ?? $delivery->cooking_at)?->toIso8601String(),
                'ship_at' => $shipAt?->toIso8601String(),
                'estimated_completion_at' => $arrivalAt?->toIso8601String(),
                'earliest_arrival_at' => $arrivalAt?->toIso8601String(),
                'preferred_time_too_early' => false,
                'estimated_notice' => 'Transferred booking schedule is retained; only the route arrival estimate changes with the address.',
            ];
        } else {
            $result['schedule'] = Delivery::previewEditSchedule(
                (int) $result['duration_minutes'],
                $validated['preferred_delivery_time'] ?? null,
                null,
                Delivery::preparationMinutesForOrder($order)
            );
        }

        return response()->json(['data' => $result]);
    }

    /**
     * Khách chỉnh sửa đơn ship ĐÃ thanh toán: địa chỉ giao và/hoặc thời điểm muốn nhận hàng (có thể tắt giờ hẹn).
     * Không thanh toán lại, không đổi món, phí ship thu riêng nên không đổi giá đơn. Tiêu hao 1 lượt sửa/tuần.
     * Điều kiện: đơn chờ duyệt/đã nhận + đã thanh toán + bếp chưa bắt đầu; đơn có hẹn còn khóa theo giờ nấu dự kiến.
     * Chạy trong 1 transaction, thứ tự khóa: user -> dòng ship -> order -> kho. Lỗi ở bước nào thì rollback hết (không mất lượt).
     */
    public function modify(Request $request, Delivery $delivery, \App\Services\DeliveryDistanceService $distanceService)
    {
        $validated = $request->validate([
            'address' => 'required|string|max:500',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'preferred_delivery_time' => 'nullable|date_format:H:i',
        ]);

        $order = $delivery->order;
        if (!$order || $order->user_id !== $request->user()->user_id) {
            return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en' ? 'You are not authorized to access this order.' : 'Bạn không có quyền truy cập đơn hàng này.'], 403);
        }

        $bookingTransfer = $this->acceptedBookingTransfer($delivery);
        if ($bookingTransfer && array_key_exists('preferred_delivery_time', $validated)
            && $validated['preferred_delivery_time'] !== $delivery->preferred_delivery_time) {
            return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en'
                ? 'The delivery time for a transferred booking cannot be changed.'
                : 'Không thể thay đổi giờ giao của đơn đặt bàn đã chuyển sang đặt ship.'], 422);
        }

        // Kiểm tra sơ bộ trước khi gọi dịch vụ bản đồ bên ngoài (sẽ kiểm tra lại có khóa dòng trong transaction)
        if ($error = $this->modifyWindowError($delivery)) {
            return response()->json(['message' => $error], 400);
        }

        // Gọi dịch vụ bản đồ NGOÀI transaction để không giữ khóa DB trong lúc chờ mạng
        try {
            $shippingResult = $this->resolveShipping(
                $distanceService,
                $validated,
                PreferredLanguage::fromRequest($request)
            );
        } catch (\RuntimeException $e) {
            return response()->json(['code' => 'delivery_route_unavailable', 'message' => $e->getMessage()], 422);
        }

        $preferredTime = $validated['preferred_delivery_time'] ?? null;
        $duration = (int) $shippingResult['duration_minutes'];
        $newAddress = trim($validated['address']);

        $now = now();
        $prepMinutes = Delivery::preparationMinutesForOrder($order);
        if (Delivery::isPreferredArrivalTooEarlyForEdit($preferredTime, $duration, $now, $prepMinutes)) {
            $earliest = Delivery::earliestArrivalForEdit($now, $duration, $prepMinutes, $preferredTime);
            return response()->json([
                'message' => 'Thời điểm giao hàng mong muốn quá sớm. Hàng sớm nhất tới lúc ' . $earliest->format('H:i') . '.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $user = \App\Models\User::whereKey($request->user()->getKey())->lockForUpdate()->first();
            $user->refreshWeeklyAttempts();

            $locked = Delivery::whereKey($delivery->getKey())->lockForUpdate()->first();
            if (!$locked) {
                DB::rollBack();
                return response()->json(['message' => 'Không tìm thấy đơn giao hàng'], 404);
            }

            if ($error = $this->modifyWindowError($locked)) {
                DB::rollBack();
                return response()->json(['message' => $error], 400);
            }

            $lockedTransfer = BookingDeliveryTransfer::where('order_id', $locked->order_id)
                ->where('status', 'accepted')->lockForUpdate()->first();
            if ($lockedTransfer && array_key_exists('preferred_delivery_time', $validated)
                && $validated['preferred_delivery_time'] !== $locked->preferred_delivery_time) {
                DB::rollBack();
                return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en'
                    ? 'The delivery time for a transferred booking cannot be changed.'
                    : 'Không thể thay đổi giờ giao của đơn đặt bàn đã chuyển sang đặt ship.'], 422);
            }

            if ($blocked = $user->modifyBlockedReason($order->order_id)) {
                DB::rollBack();
                return response()->json($blocked, 422);
            }

            $oldPreferred = $locked->preferred_delivery_time ? substr((string) $locked->preferred_delivery_time, 0, 5) : null;
            if (trim((string) $locked->address) === $newAddress && $oldPreferred === $preferredTime) {
                DB::rollBack();
                return response()->json(['message' => 'Không có thông tin nào thay đổi so với đơn hiện tại.'], 422);
            }

            // Kho: nhả giữ chỗ / trả hàng lên kệ của lịch cũ, cập nhật đơn ship + lịch nấu/giao mới,
            // rồi ghi kho lại theo lịch mới (ngày nấu có thể đổi nếu quá 22:00 thì dời sang sáng hôm sau).
            $lockedOrder = \App\Models\Order::whereKey($order->getKey())->lockForUpdate()->first();
            if ($lockedOrder->stock_deducted_at !== null) {
                DB::rollBack();
                return response()->json(['message' => 'Bếp đã bắt đầu chuẩn bị, không thể sửa đơn.'], 409);
            }
            if (!$lockedTransfer && $locked->delivery_status !== 'waiting_approval') {
                \App\Models\Stock::releaseReservationForOrder($lockedOrder, 'delivery_schedule_changed', (int) $user->user_id);
            }

            $deliveryChanges = [
                'address' => $newAddress,
                'distance_km' => $shippingResult['distance_km'],
                'estimated_duration_minutes' => $duration,
                'destination_lat' => $shippingResult['lat'],
                'destination_lng' => $shippingResult['lng'],
            ];
            if (!$lockedTransfer) {
                $deliveryChanges['preferred_delivery_time'] = $preferredTime;
                $deliveryChanges['shipping_fee'] = $shippingResult['shipping_fee'];
            }
            $locked->fill($deliveryChanges);
            if ($lockedTransfer) {
                // Preserve the original booking preparation and dispatch windows.
                if ($locked->ship_at) $locked->estimated_completion_at = $locked->ship_at->copy()->addMinutes($duration);
            } else {
                $locked->setRelation('order', $lockedOrder);
                $locked->applyCookingSchedule(now());
            }
            $locked->save();

            if (!$lockedTransfer && $locked->delivery_status !== 'waiting_approval') {
                try {
                    $stockPlan = \App\Models\Stock::planOrder($lockedOrder);
                    \App\Models\Stock::reserveForOrder($lockedOrder, $stockPlan['date'], (int) $user->user_id);
                } catch (\App\Exceptions\StockUnavailableException $e) {
                    DB::rollBack();
                    return response()->json(
                        \App\Models\Stock::shortagePayload(['status' => 'insufficient', 'out_of_stock' => $e->issues]),
                        422
                    );
                }
            }

            $user->consumeModifyAttempt();

            DB::commit();

            return response()->json([
                'message' => 'Chỉnh sửa đơn giao hàng thành công',
                'modify_attempts_left' => (int) $user->modify_attempts_left,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);
            return response()->json(['code' => 'delivery_request_failed', 'message' => 'Không thể xử lý yêu cầu giao hàng lúc này.'], 500);
        }
    }

    /** Lý do đơn ship không còn sửa được (null = còn sửa được). */
    private function modifyWindowError(Delivery $delivery): ?string
    {
        if ($delivery->D_payment_status !== 'paid' || !in_array($delivery->delivery_status, ['waiting_approval', 'scheduled'], true)) {
            return 'Đơn hàng đang được chuẩn bị hoặc đã kết thúc, không thể chỉnh sửa.';
        }

        if (!$delivery->canBeModified()) {
            return 'Đơn hàng đã tới giờ chuẩn bị, không thể chỉnh sửa.';
        }

        return null;
    }

    private function acceptedBookingTransfer(Delivery $delivery): ?BookingDeliveryTransfer
    {
        return BookingDeliveryTransfer::where('order_id', $delivery->order_id)
            ->where('status', 'accepted')->first();
    }

    /** Ưu tiên toạ độ GPS (nếu có) để tính khoảng cách, giống lúc tạo đơn ship (OrderController::store). */
    private function resolveShipping(\App\Services\DeliveryDistanceService $service, array $data, string $language): array
    {
        if (!empty($data['lat']) && !empty($data['lng'])) {
            return $service->calculateForCoordinates((float) $data['lat'], (float) $data['lng'], $language);
        }

        return $service->calculateForAddress($data['address']);
    }

}
