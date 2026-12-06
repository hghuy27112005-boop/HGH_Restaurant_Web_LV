<?php

namespace App\Http\Controllers;

use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\Bill;
use App\Models\Order;
use App\Models\Dish;
use App\Models\Delivery;
use App\Models\BookingTable;
use App\Services\OrderCodeGenerator;
use App\Support\PreferredLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BillController extends Controller
{
    /**
     * Create new bill
     *
     * ⚠️ Đây là hàm DUY NHẤT tạo Order + BookingTable/Delivery + Bill cho luồng
     * "Xác nhận đặt bàn và thanh toán ngay" ở BookingsPage.jsx. Không còn gọi
     * OrderController::store() riêng nữa để tránh tạo trùng 2 Order/Booking.
     */
    public function store(Request $request)
    {
        $this->rejectLegacyRecipeCustomization($request);
        if (!$request->user()->hasOrderPhone()) {
            return response()->json([
                'code' => 'order_phone_required',
                'message' => PreferredLanguage::fromRequest($request) === 'en'
                    ? 'Please add a phone number to place an order.'
                    : 'Vui lòng nhập số điện thoại để thực hiện đơn hàng.',
            ], 422);
        }

        $validated = $request->validate([
            'order_type' => 'required|in:booking_table,delivery',
            'payment_method' => 'sometimes|in:vnpay',
            'items' => 'required|array|min:1',
            'items.*.dish_id' => 'required|exists:dishes,dish_id',
            'items.*.quantity' => 'required|integer|min:1|max:' . \App\Models\Stock::ORDER_LIMIT,
            'items.*.price_tier' => 'nullable|in:low,standard,high',
            'delivery.address' => 'required_if:order_type,delivery|string|max:500',
            'booking_table' => 'required_if:order_type,booking_table|array',
            'booking_table.tables' => 'required_if:order_type,booking_table|array|min:1|max:3',
            'booking_table.tables.*' => 'integer|distinct|exists:restaurant_tables,table_number',
            'booking_table.guest_count' => 'required_if:order_type,booking_table|integer|min:1|max:40',
            'booking_table.together' => 'required_with:booking_table.guest_count|boolean',
            'booking_table.required_floor' => 'nullable|integer|between:0,3',
            'booking_table.start_date' => 'required_if:order_type,booking_table|date_format:Y-m-d|after_or_equal:today|before_or_equal:' . now()->addDays(60)->format('Y-m-d'),
            'booking_table.start_time' => 'required_if:order_type,booking_table|date_format:H:i',
            'booking_table.end_time' => 'required_if:order_type,booking_table|date_format:H:i',
        ]);

        if ($validated['order_type'] === 'delivery' && count($validated['items']) === 0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Đơn ship cần có ít nhất một món.']);
        }
        \App\Models\Stock::assertCartLineLimits($validated['items']);
        if ($validated['order_type'] === 'booking_table') {
            // Kiểm tra khung giờ ở backend (không chỉ tin frontend): 07:00-22:00, tối đa 90 phút
            [$sH, $sM] = array_map('intval', explode(':', $validated['booking_table']['start_time']));
            [$eH, $eM] = array_map('intval', explode(':', $validated['booking_table']['end_time']));
            $startMinutes = $sH * 60 + $sM;
            $endMinutes = $eH * 60 + $eM;

            if ($startMinutes < 7 * 60 || $endMinutes > 22 * 60) {
                return response()->json(['message' => 'Giờ đặt bàn phải nằm trong khung 07:00 - 22:00.'], 422);
            }
            if ($endMinutes <= $startMinutes) {
                return response()->json(['message' => 'Giờ về phải sau giờ đến.'], 422);
            }
            if ($endMinutes - $startMinutes > 90) {
                return response()->json(['message' => 'Chỉ được đặt bàn tối đa 90 phút.'], 422);
            }

            $bookingStart = \Carbon\Carbon::parse($validated['booking_table']['start_date'] . ' ' . $validated['booking_table']['start_time']);
            $hasPreorder = count($validated['items']) > 0;
            $portionCount = array_sum(array_map(fn ($item) => (int) $item['quantity'], $validated['items']));
            $prepMinutes = $hasPreorder ? Delivery::preparationMinutesForPortions($portionCount) : 0;
            $earliestStart = Delivery::earliestBookingArrivalForDateAt(now(), $validated['booking_table']['start_date'], $prepMinutes);
            if ($bookingStart->lt($earliestStart)) {
                return response()->json([
                    'code' => 'booking_preparation_time_too_early',
                    'earliest_start_at' => $earliestStart->toIso8601String(),
                    'preparation_minutes' => $prepMinutes,
                    'message' => PreferredLanguage::fromRequest($request) === 'en'
                        ? "Preordered dishes need about {$prepMinutes} minutes to prepare. Choose an arrival time no earlier than {$earliestStart->format('H:i d/m/Y')}."
                        : "Món đặt trước cần khoảng {$prepMinutes} phút chuẩn bị. Vui lòng chọn giờ đến từ {$earliestStart->format('H:i d/m/Y')} trở đi.",
                ], 422);
            }
        }

        if ($validated['order_type'] === 'delivery') {
            try {
                app(\App\Services\DeliveryDistanceService::class)->calculateForAddress($validated['delivery']['address']);
            } catch (\RuntimeException $exception) {
                throw \Illuminate\Validation\ValidationException::withMessages(['delivery.address' => $exception->getMessage()]);
            }
        }

        DB::beginTransaction();
        try {
            // Serialize daily MAX + 1 code allocation across all order creation paths.
            DB::select('SELECT pg_advisory_xact_lock(6142026)');

            $tableRecords = collect();
            if ($validated['order_type'] === 'booking_table' && isset($validated['booking_table']['guest_count'])) {
                $seating = $validated['booking_table'];
                app(\App\Services\SeatingPlanner::class)->assertEfficientSelection($seating['tables'], $seating + ['date' => $seating['start_date']], PreferredLanguage::fromRequest($request), true);
                $occupied = app(\App\Services\SeatingPlanner::class)->occupied($seating['start_date'], $seating['start_time'], $seating['end_time']);
                if (array_intersect($occupied, $seating['tables'])) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['tables' => PreferredLanguage::fromRequest($request) === 'en' ? 'Some selected tables are no longer available. Please choose again.' : 'Một số bàn đã có người đặt. Vui lòng chọn lại.']);
                }
                $tableRecords = \App\Models\RestaurantTable::where('is_active', true)->whereIn('table_number', $seating['tables'])->lockForUpdate()->get()->keyBy('table_number');
                if ($tableRecords->count() !== count($seating['tables'])) throw \Illuminate\Validation\ValidationException::withMessages(['tables' => PreferredLanguage::fromRequest($request) === 'en' ? 'Some selected tables are no longer active.' : 'Một số bàn đã ngừng phục vụ. Vui lòng chọn lại.']);
            }

            // Lấy giá thật từ bảng dishes — KHÔNG tin price_at_order do client gửi lên,
            // vì client có thể chỉnh sửa giá trước khi gửi request.
            $dishIds = collect($validated['items'])->pluck('dish_id')->unique();
            $dishes  = Dish::whereIn('dish_id', $dishIds)
                ->where('is_active', true)
                ->lockForUpdate()
                ->get()
                ->keyBy('dish_id');

            if ($dishes->count() !== $dishIds->count()) {
                DB::rollBack();
                return response()->json([
                    'code' => 'order_request_failed',
                    'message' => 'Một hoặc nhiều món hiện không được bán.',
                ], 422);
            }
            app(\App\Services\SellableDishService::class)->assertDishIds(
                $dishIds->all(), true, PreferredLanguage::fromRequest($request)
            );

            $subtotal = 0;
            $itemsWithRealPrice = [];

            foreach ($validated['items'] as $item) {
                $dish = $dishes->get($item['dish_id']);

                if (!$dish) {
                    DB::rollBack();
                    return response()->json([
                        'message' => "Món ăn không tồn tại (dish_id: {$item['dish_id']})",
                    ], 422);
                }

                $tier = $item['price_tier'] ?? 'standard';
                $profile = $dish->priceProfile;
                if ($profile) {
                    $realPrice = (float) match ($tier) { 'low' => $profile->price_low, 'high' => $profile->price_high, default => $profile->price_standard };
                } else {
                    if ($tier !== 'standard') {
                        DB::rollBack();
                        return response()->json(['code' => 'price_variant_invalid', 'message' => $request->header('Accept-Language') === 'en' ? 'The selected dish price is no longer available.' : 'Mức giá món ăn không còn hợp lệ.'], 422);
                    }
                    $realPrice = (float) $dish->price;
                }
                $pricingSnapshot = app(\App\Services\TieredRecipeService::class)->orderPricingSnapshot(
                    $dish,
                    $tier,
                    null,
                    (int) $request->user()->user_id,
                    $request->header('Accept-Language') === 'en' ? 'en' : 'vi'
                );
                $realPrice += (int) $pricingSnapshot['price_adjustment'];
                $subtotal += $realPrice * $item['quantity'];

                $itemsWithRealPrice[] = [
                    'dish_id'  => $item['dish_id'],
                    'quantity' => $item['quantity'],
                    'price'    => $realPrice,
                    'price_tier' => $tier,
                    'ingredient_quantities_snapshot' => $pricingSnapshot['ingredient_quantities'],
                ];
            }

            $user = $request->user();

            $overLimit = \App\Models\Stock::orderLimitIssues($itemsWithRealPrice);
            if ($overLimit) {
                DB::rollBack();
                return response()->json(\App\Models\Stock::shortagePayload(['status' => 'over_limit', 'over_limit' => $overLimit]), 422);
            }

            $totalAmount = round($subtotal, 2);

            $generator = new OrderCodeGenerator();
            $todayDmy = today()->format('dmy');

            // Dùng MAX(order_stt) thay vì COUNT(*) để sinh số thứ tự tiếp theo — tránh
            // trường hợp số bị lùi lại (và trùng khóa chính) khi có đơn cũ bị xóa
            // (ví dụ: cascade xóa khi admin xóa tài khoản người dùng).
            $maxOrderStt = Order::whereDate('created_at', today())->max('order_stt');
            $orderSequence = $maxOrderStt ? ((int) $maxOrderStt) + 1 : 1;

            $maxDeliverySeq = Delivery::where('delivery_id', 'like', $todayDmy . '2%')
                ->selectRaw('MAX(CAST(RIGHT(delivery_id, 3) AS INTEGER)) as max_seq')
                ->value('max_seq');
            $deliverySequence = $maxDeliverySeq ? ((int) $maxDeliverySeq) + 1 : 1;

            $orderId = $generator->generateOrderId(today()->toDateString(), $orderSequence);
            $orderStt = $generator->generateOrderStt($orderSequence);
            $relatedId = $orderId;

            // Create Order
            $order = Order::create([
                'order_id' => $orderId,
                'order_stt' => $orderStt,
                'user_id' => $request->user()->user_id,
                'order_type' => $validated['order_type'],
                'guest_count' => $validated['booking_table']['guest_count'] ?? null,
                'seating_together' => $validated['booking_table']['together'] ?? false,
                'subtotal_price' => $subtotal,
                'created_at' => now(),
            ]);

            // Add order items — dùng giá thật lấy từ DB, không dùng giá client gửi
            foreach ($itemsWithRealPrice as $item) {
                \App\Models\OrderItem::create([
                    'order_id' => $orderId,
                    'dish_id' => $item['dish_id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['price'],
                    'price_tier' => $item['price_tier'] ?? 'standard',
                    'ingredient_quantities_snapshot' => $item['ingredient_quantities_snapshot'] ?? null,
                ]);
            }

            // Create delivery if takeout
            if ($validated['order_type'] === 'delivery') {
                $delivery = \App\Models\Delivery::create([
                    'delivery_id' => $generator->generateDeliveryId($validated['delivery']['delivery_date'] ?? today()->toDateString(), $deliverySequence),
                    'order_id' => $orderId,
                    'address' => $validated['delivery']['address'],
                    'D_payment_status' => 'unpaid',
                    'delivery_status' => 'waiting_payment',
                ]);
                $relatedId = $delivery->delivery_id;
            }

            // Create booking_table if booking
            if ($validated['order_type'] === 'booking_table') {
                $startTime = $validated['booking_table']['start_time']; // e.g. "07:30"
                $endTime   = $validated['booking_table']['end_time'];   // e.g. "09:00"

                $bookingDate = $validated['booking_table']['start_date'];
                $bookingDatePrefix = \Carbon\Carbon::parse($bookingDate)->format('dmy') . '1';

                // Dùng MAX(số thứ tự đã dùng) thay vì COUNT(*) để tránh bị lùi số khi
                // có booking cũ bị xóa (ví dụ: cascade xóa khi admin xóa tài khoản).
                $maxBookingSeq = BookingTable::where('booking_id', 'like', $bookingDatePrefix . '%')
                    ->selectRaw('MAX(CAST(RIGHT(booking_id, 3) AS INTEGER)) as max_seq')
                    ->value('max_seq');
                $baseCount = $maxBookingSeq ?? 0;

                // booking_stt đếm theo SỐ ĐƠN (order_id khác nhau), không theo số bàn —
                // để tránh nhảy số khi 1 đơn đặt nhiều bàn cùng lúc.
                $maxBookingSttSeq = BookingTable::where('booking_date', $bookingDate)
                    ->where('booking_stt', 'like', $bookingDatePrefix . '%')
                    ->selectRaw('MAX(CAST(RIGHT(booking_stt, 3) AS INTEGER)) as max_seq')
                    ->value('max_seq');
                $orderCountForDate = $maxBookingSttSeq ?? 0;
                $bookingStt = $generator->generateBookingStt($bookingDate, $orderCountForDate + 1);

                $tableIndex = 0;

                foreach ($validated['booking_table']['tables'] as $tableNumber) {
                    $seq = $baseCount + $tableIndex + 1;
                    $bookingId = $generator->generateBookingId($bookingDate, $seq);
                    if ($tableIndex === 0) {
                        $relatedId = $bookingStt;
                    }
                    $tableIndex++;

                    BookingTable::create([
                        'booking_id'       => $bookingId,
                        'booking_stt'      => $bookingStt,
                        'order_id'         => $orderId,
                        'table_number'     => $tableNumber,
                        'restaurant_table_id' => $tableRecords->get($tableNumber)->restaurant_table_id,
                        'booking_date'     => $validated['booking_table']['start_date'],
                        'start_time'       => $startTime,
                        'end_time'         => $endTime,
                        'B_payment_status' => 'unpaid',
                        'booking_status'   => 'waiting_info',
                    ]);
                }
            }

            // Create Bill — booking_table orders are paid immediately at checkout
            $isBooking = $validated['order_type'] === 'booking_table';
            $billId = $generator->generateBillId($validated['order_type'], $relatedId);

            $bill = Bill::create([
                'bill_id'                          => $billId,
                'order_id'                         => $orderId,
                'user_id'                          => $user->user_id,
                'total_price'                      => $totalAmount,
                // Only a verified VNPay callback may mark the bill as paid.
                'payment_method'                   => 'unpaid',
                'created_at'                        => now(),
            ]);

            // Checkout only creates an unpaid bill. The order enters the restaurant
            // queue only after a verified VNPay callback confirms payment.

            DB::commit();

            return response()->json([
                'data' => [
                    'bill_id'                => $bill->bill_id,
                    'order_id'               => $order->order_id,
                    'order_stt'              => $order->order_stt,
                    'subtotal'               => $subtotal,
                    'total_price'            => $totalAmount,
                ],
                'message' => PreferredLanguage::fromRequest($request) === 'en' ? 'Bill created successfully.' : 'Đã tạo hóa đơn thành công.',
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json(['code' => 'recipe_variant_invalid', 'message' => $e->validator->errors()->first()], 422);
        } catch (\Illuminate\Database\QueryException $e) {
            DB::rollBack();
            if ($e->getCode() === '23P01') {
                return response()->json([
                    'message' => 'Bàn bạn chọn đã bị chiếm dụng. Vui lòng đặt lại.',
                ], 422);
            }
            report($e);
            return response()->json(['code' => 'server_error', 'message' => 'Có lỗi xảy ra. Vui lòng thử lại.'], 500);
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);
            return response()->json(['code' => 'server_error', 'message' => 'Có lỗi xảy ra. Vui lòng thử lại.'], 500);
        }
    }

    private function rejectLegacyRecipeCustomization(Request $request): void
    {
        $legacyKeys = ['customization_id', 'customization_name', 'ingredients', 'removed_ingredients', 'selection', 'template_key', 'replacements', 'removed_ingredient_ids', 'add_on_ingredient_ids'];
        foreach ((array) $request->input('items', []) as $index => $item) {
            if (!is_array($item)) continue;
            foreach ($legacyKeys as $key) {
                if (array_key_exists($key, $item)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "items.{$index}.{$key}" => PreferredLanguage::fromRequest($request) === 'en'
                            ? 'Customer recipe customization is no longer supported. Choose a standard portion size.'
                            : 'Không còn hỗ trợ tùy chỉnh công thức khi đặt món. Vui lòng chọn khẩu phần chuẩn.',
                    ]);
                }
            }
        }
    }

    public function exportPDF(Request $request, Bill $bill)
    {
        $bill->load(['order.user', 'order.items.dish.priceProfile', 'order.bookings', 'order.delivery']);

        $user = auth()->user();
        if (!$bill->order || ($bill->order->user_id !== $user->user_id && $user->role !== 'admin' && $user->role !== 'staff')) {
            abort(403, 'Bạn không có quyền xem hóa đơn này.');
        }

        $language = PreferredLanguage::fromRequest($request);
        $pdf = Pdf::loadView('pdf.invoice', compact('bill', 'language'));

        $filename = ($language === 'en' ? 'invoice-' : 'hoa-don-') . $bill->bill_id . '.pdf';
        return $pdf->stream($filename);
    }

    /**
     * Export PDF for admin - no owner check
     */
    public function exportPDFAdmin(Request $request, Bill $bill)
    {
        $bill->load(['order.user', 'order.items.dish.priceProfile', 'order.bookings', 'order.delivery']);

        $language = PreferredLanguage::fromRequest($request);
        $pdf = Pdf::loadView('pdf.invoice', compact('bill', 'language'));

        $filename = ($language === 'en' ? 'invoice-' : 'hoa-don-') . $bill->bill_id . '.pdf';
        return $pdf->stream($filename);
    }

}
