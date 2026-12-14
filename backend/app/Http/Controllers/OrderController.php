<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Delivery;
use App\Models\Dish;
use App\Models\Stock;
use App\Services\OrderCodeGenerator;
use App\Support\PreferredLanguage;

class OrderController extends Controller
{
    
    public function store(Request $request, \App\Services\DeliveryDistanceService $distanceService)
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
            'order_type' => 'required|in:delivery', // đơn đặt bàn chỉ tạo qua BillController::store (nơi áp luật đặt bàn)
            'payment_method' => 'sometimes|in:vnpay',
            'items' => 'required|array|min:1',
            'items.*.dish_id' => 'required|exists:dishes,dish_id',
            'items.*.price_tier' => 'nullable|in:low,standard,high',
            'items.*.quantity' => 'required|integer|min:1|max:' . Stock::ORDER_LIMIT,
            'delivery.address' => 'required_if:order_type,delivery|string|max:500',
            'delivery.lat' => 'nullable|numeric|between:-90,90',
            'delivery.lng' => 'nullable|numeric|between:-180,180',
            'delivery.preferred_delivery_time' => ['nullable', 'date_format:H:i'],
            'booking_table' => 'required_if:order_type,booking_table|array',
            'booking_table.tables' => 'required_if:order_type,booking_table|array',
            'booking_table.start_date' => 'required_if:order_type,booking_table|date',
            'booking_table.start_time' => 'required_if:order_type,booking_table|string',
            'booking_table.end_time' => 'required_if:order_type,booking_table|string',
        ]);

        Stock::assertCartLineLimits($validated['items']);
        app(\App\Services\SellableDishService::class)->assertDishIds(
            array_column($validated['items'], 'dish_id'), false, PreferredLanguage::fromRequest($request)
        );
        DB::beginTransaction();
        try {
            // Serialize daily MAX + 1 code allocation across all order creation paths.
            DB::select('SELECT pg_advisory_xact_lock(6142026)');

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
                    $realPrice = (float) match ($tier) {
                        'low' => $profile->price_low,
                        'high' => $profile->price_high,
                        default => $profile->price_standard,
                    };
                } else {
                    if ($tier !== 'standard') {
                        DB::rollBack();
                        return response()->json(['code' => 'price_variant_invalid', 'message' => $request->header('Accept-Language') === 'en' ? 'The selected dish price is no longer available.' : 'Mức giá món ăn không còn hợp lệ.'], 422);
                    }
                    $realPrice = (float) $dish->price;
                }
                $pricingSnapshot = app(\App\Services\TieredRecipeService::class)->orderPricingSnapshot(
                    $dish, $tier, null, (int) $request->user()->user_id,
                    $request->header('Accept-Language') === 'en' ? 'en' : 'vi'
                );
                $realPrice += (int) $pricingSnapshot['price_adjustment'];
                $subtotal += $realPrice * $item['quantity'];

                $itemsWithRealPrice[] = [
                    'dish_id'  => $item['dish_id'],
                    'price_tier' => $tier,
                    'ingredient_quantities_snapshot' => $pricingSnapshot['ingredient_quantities'],
                    'quantity' => $item['quantity'],
                    'price'    => $realPrice,
                ];
            }
            
            $overLimit = \App\Models\Stock::orderLimitIssues($itemsWithRealPrice);
            if ($overLimit) {
                DB::rollBack();
                return response()->json(\App\Models\Stock::shortagePayload(['status' => 'over_limit', 'over_limit' => $overLimit]), 422);
            }

            $totalAmount = round($subtotal, 2);

            $generator = new OrderCodeGenerator();
            // Dùng MAX(order_stt) thay vì COUNT(*) để sinh số thứ tự tiếp theo — tránh
            // trường hợp số bị lùi lại (và trùng khóa chính) khi có đơn cũ bị xóa
            // (ví dụ: cascade xóa khi admin xóa tài khoản người dùng).
            $maxOrderStt = Order::whereDate('created_at', today())->max('order_stt');
            $orderSequence = $maxOrderStt ? ((int) $maxOrderStt) + 1 : 1;
            $orderId = $generator->generateOrderId(today()->toDateString(), $orderSequence);
            $orderStt = $generator->generateOrderStt($orderSequence);

            $order = Order::create([
                'order_id' => $orderId,
                'order_stt' => $orderStt,
                'user_id' => $request->user()->user_id,
                'order_type' => $validated['order_type'],
                'subtotal_price' => $subtotal,
                'created_at' => now(),
            ]);

            foreach ($itemsWithRealPrice as $item) {
                \App\Models\OrderItem::create([
                    'order_id' => $orderId,
                    'dish_id' => $item['dish_id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['price'],
                    'price_tier' => $item['price_tier'],
                    'ingredient_quantities_snapshot' => $item['ingredient_quantities_snapshot'],
                ]);
            }

            if ($validated['order_type'] === 'delivery') {
                $todayDmy = today()->format('dmy');
                // Tương tự order_stt: dùng MAX số thứ tự đã dùng thay vì COUNT(*).
                $maxDeliverySeq = Delivery::where('delivery_id', 'like', $todayDmy . '2%')
                    ->selectRaw('MAX(CAST(RIGHT(delivery_id, 3) AS INTEGER)) as max_seq')
                    ->value('max_seq');
                $delSequence = $maxDeliverySeq ? ((int) $maxDeliverySeq) + 1 : 1;
                $deliveryId = $generator->generateDeliveryId(today()->toDateString(), $delSequence);

                // Nếu Frontend gửi kèm toạ độ GPS thật (khách dùng nút "Tự động lấy vị
                // trí"), ưu tiên dùng toạ độ để tính khoảng cách — chính xác hơn geocode
                // từ chuỗi địa chỉ do khách tự gõ. Nếu không có toạ độ, geocode như cũ.
                try {
                    if (!empty($validated['delivery']['lat']) && !empty($validated['delivery']['lng'])) {
                        $shippingResult = $distanceService->calculateForCoordinates(
                            (float) $validated['delivery']['lat'],
                            (float) $validated['delivery']['lng'],
                            PreferredLanguage::fromRequest($request)
                        );
                    } else {
                        $shippingResult = $distanceService->calculateForAddress($validated['delivery']['address']);
                    }
                } catch (\RuntimeException $e) {
                    DB::rollBack();
                    return response()->json([
                        'code' => 'stock_unavailable',
                        'message' => $e->getMessage(),
                    ], 422);
                }

                $preferredDeliveryTime = $validated['delivery']['preferred_delivery_time'] ?? null;
                $prepMinutes = Delivery::preparationMinutesForPortions((int) collect($validated['items'])->sum('quantity'));
                if ($preferredDeliveryTime) {
                    $durationMinutes = (int) $shippingResult['duration_minutes'];
                    if (Delivery::isPreferredArrivalTooEarly($preferredDeliveryTime, $durationMinutes, now(), $prepMinutes)) {
                        $earliest = Delivery::earliestArrivalAt(now(), $durationMinutes, $prepMinutes);
                        DB::rollBack();
                        return response()->json([
                            'message' => \App\Support\PreferredLanguage::fromRequest($request) === 'en'
                                ? 'The requested arrival time is too early. The earliest estimated arrival is ' . $earliest->format('H:i d/m/Y') . '.'
                                : 'Thời điểm nhận mong muốn quá sớm. Giờ nhận sớm nhất dự tính là ' . $earliest->format('H:i d/m/Y') . '.',
                        ], 422);
                    }
                }

                \App\Models\Delivery::create([
                    'delivery_id' => $deliveryId,
                    'order_id' => $orderId,
                    'address' => $validated['delivery']['address'],
                    'distance_km' => $shippingResult['distance_km'],
                    'estimated_duration_minutes' => $shippingResult['duration_minutes'],
                    'preferred_delivery_time' => $preferredDeliveryTime,
                    'estimated_duration_minutes' => $shippingResult['duration_minutes'],
                    'shipping_fee' => $shippingResult['shipping_fee'],
                    'destination_lat' => $shippingResult['lat'],
                    'destination_lng' => $shippingResult['lng'],
                    'D_payment_status' => 'unpaid',
                    'delivery_status' => 'waiting_payment',
                ]);
            }

            if ($validated['order_type'] === 'booking_table') {
                $startTime = $validated['booking_table']['start_time']; 
                $endTime   = $validated['booking_table']['end_time'];   

                $bookingDate = $validated['booking_table']['start_date'];
                $bookingDatePrefix = \Carbon\Carbon::parse($bookingDate)->format('dmy') . '1';
                $maxBookingSeq = \App\Models\BookingTable::where('booking_id', 'like', $bookingDatePrefix . '%')
                    ->selectRaw('MAX(CAST(RIGHT(booking_id, 3) AS INTEGER)) as max_seq')
                    ->value('max_seq');
                $baseCount = $maxBookingSeq ?? 0;
                $tableIndex = 0;
                $tableRecords = \App\Models\RestaurantTable::where('is_active', true)
                    ->whereIn('table_number', $validated['booking_table']['tables'])->lockForUpdate()->get()->keyBy('table_number');
                if ($tableRecords->count() !== count($validated['booking_table']['tables'])) {
                    DB::rollBack();
                    return response()->json(['message' => 'Một hoặc nhiều bàn không còn hoạt động.'], 422);
                }

                foreach ($validated['booking_table']['tables'] as $tableNumber) {
                    $seq = $baseCount + $tableIndex + 1;
                    $bookingId = $generator->generateBookingId($bookingDate, $seq);
                    $tableIndex++;

                    \App\Models\BookingTable::create([
                        'booking_id'       => $bookingId,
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

            DB::commit();

            return response()->json([
                'data' => [
                    'order_id'               => $orderId,
                    'subtotal'               => $subtotal,
                ],
                'message' => PreferredLanguage::fromRequest($request) === 'en' ? 'Order created successfully.' : 'Đã tạo đơn hàng thành công.',
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json(['code' => 'recipe_variant_invalid', 'message' => $e->validator->errors()->first()], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);
            return response()->json(['code' => 'order_request_failed', 'message' => 'Không thể xử lý đơn hàng lúc này.'], 500);
        }
    }

    /**
     * Kiểm tra giới hạn mỗi đơn với các món đang có và món sắp thêm vào giỏ.
     * Dùng khi thêm món vào giỏ (MenuPage, DishDetailPage). Giỏ chỉ có 1 món thì cũng kiểm tra bình thường.
     */
    public function checkCartIngredients(Request $request)
    {
        $this->rejectLegacyRecipeCustomization($request);
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.dish_id' => 'required|exists:dishes,dish_id',
            'items.*.price_tier' => 'nullable|in:low,standard,high',
            'items.*.quantity' => 'required|integer|min:1|max:' . Stock::ORDER_LIMIT,
        ]);

        Stock::assertCartLineLimits($validated['items']);
        app(\App\Services\SellableDishService::class)->assertDishIds(
            array_column($validated['items'], 'dish_id'), false, PreferredLanguage::fromRequest($request)
        );
        $dishes = Dish::whereIn('dish_id', array_column($validated['items'], 'dish_id'))->get()->keyBy('dish_id');
        foreach ($validated['items'] as &$item) {
            $pricing = app(\App\Services\TieredRecipeService::class)->orderPricingSnapshot(
                $dishes[$item['dish_id']],
                $item['price_tier'] ?? 'standard',
                null,
                (int) $request->user()->user_id,
                PreferredLanguage::fromRequest($request)
            );
            $item['ingredient_quantities_snapshot'] = $pricing['ingredient_quantities'];
        }
        unset($item);

        $overLimit = Stock::orderLimitIssues($validated['items']);
        if ($overLimit) {
            return response()->json(Stock::shortagePayload(['status' => 'over_limit', 'over_limit' => $overLimit]), 422);
        }

        return response()->json(['ok' => true]);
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

    public function destroy(Request $request, Order $order)
    {
        if ($order->user_id !== $request->user()->user_id) {
            return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en' ? 'You are not authorized to cancel this order.' : 'Bạn không có quyền hủy đơn hàng này.'], 403);
        }

        $existingBill = \App\Models\Bill::where('order_id', $order->order_id)->first();
        if ($existingBill && !in_array($existingBill->payment_method, [null, 'unpaid'], true)) {
            return response()->json(['message' => 'Đơn hàng đã thanh toán, không thể xóa.'], 422);
        }

        // Order deletion should cascade to related items, booking tables, deliveries, and bills.
        try {
            // Đơn chưa thanh toán thì chưa từng bị trừ kho (kho chỉ trừ lúc nấu / trước giờ đặt bàn 60'),
            // nên không cần hoàn kho ở đây.

            $order->delete();
            return response()->json(['message' => 'Đã xóa đơn hàng thành công'], 200);
        } catch (\Exception $e) {
            report($e);
            return response()->json(['code' => 'order_request_failed', 'message' => 'Không thể xử lý đơn hàng lúc này.'], 500);
        }
    }

    public function myBillsJson(Request $request)
    {
        $request->validate([
            'invoice_search' => ['nullable', 'string', 'regex:/\A[0-9]{1,10}\z/'],
        ]);

        $query = Order::where('user_id', $request->user()->user_id);

        if ($request->filled('order_type')) {
            if ($request->order_type === 'delivery') {
                $query->where(function ($orders) {
                    $orders->where('order_type', 'delivery')
                        ->orWhereHas('delivery');
                });
            } elseif ($request->order_type === 'booking_table') {
                // Keep converted bookings in delivery history, including legacy rows
                // whose order_type predates the transfer workflow update.
                $query->where('order_type', 'booking_table')->whereDoesntHave('delivery');
            } else {
                $query->where('order_type', $request->order_type);
            }
        }

        if ($request->filled('invoice')) {
            $query->whereHas('bill', fn ($q) => $q->where('bill_id', (string) $request->input('invoice')));
        } elseif ($request->filled('invoice_search')) {
            $pattern = '%' . $request->input('invoice_search') . '%';
            $query->where(function ($q) use ($pattern) {
                $q->where('order_id', 'like', $pattern)
                    ->orWhereHas('bill', fn ($bill) => $bill->where('bill_id', 'like', $pattern));
            });
        }

        $orders = $query->with(['bill', 'items.dish.priceProfile', 'bookings', 'delivery', 'bookingDeliveryTransfer'])
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        // Flatten to bill-centric objects so frontend can read bill_id, booking_table, delivery etc.
        $data = $orders->map(function ($order) {
            $bill = $order->bill;
            if (!$bill) return null;

            $delivery = $order->delivery;
            // All booking rows for this order (one per table)
            $bookingRows = $order->bookings;
            $firstBooking = $bookingRows->first();
            $transferDeadline = null;
            if ($bookingRows->isNotEmpty()) {
                $firstArrival = $bookingRows->map(fn ($booking) => $booking->startsAt()->setTimeFromTimeString((string) $booking->start_time))->min();
                $transferDeadline = $firstArrival;
            }

            $refundRequest = \App\Models\RefundRequest::where('order_id', $order->order_id)->first();
            $transfer = $order->bookingDeliveryTransfer;
            return [
                'bill_id'              => $bill->bill_id,
                'order_id'             => $order->order_id,
                'order_stt'            => $order->order_stt,
                'order_type'           => $delivery ? 'delivery' : $order->order_type,
                'guest_count'          => $delivery ? null : $order->guest_count,
                'seating_together'     => $delivery ? null : $order->seating_together,
                'subtotal_price'       => $order->subtotal_price,   // giá gốc trước khi giảm giá
                'total_price'          => $bill->total_price,        // số tiền đã ghi nhận trên bill (sau ưu đãi VNPay nếu có)
                'sale_off_percentage'  => $bill->sale_off_percentage,   // % giảm giá sự kiện đã áp dụng (null nếu không dùng)
                'sale_off_total_price' => $bill->sale_off_total_price, // giá sau khi áp giảm giá sự kiện (null nếu không dùng)
                'payment_method'       => $bill->payment_method,
                'is_paid'        => ($delivery ? $delivery->D_payment_status : ($order->isDelivery() ? $delivery?->D_payment_status : $firstBooking?->B_payment_status)) === 'paid',
                'status'         => ($delivery ? $delivery->D_payment_status : ($order->isDelivery() ? $delivery?->D_payment_status : $firstBooking?->B_payment_status)),
                'refund_request' => $refundRequest ? ['status' => $refundRequest->status, 'amount' => (float) $refundRequest->amount] : null,
                'created_at'     => $order->created_at,
                'stock_deducted_at' => $order->stock_deducted_at,
                'booking_table'  => $firstBooking && !$delivery ? [
                    // Shared info (same for all tables in this order)
                    'booking_date'     => $firstBooking->booking_date?->format('Y-m-d'),
                    'start_time'       => \Carbon\Carbon::parse($firstBooking->start_time)->format('H:i'),
                    'end_time'         => \Carbon\Carbon::parse($firstBooking->end_time)->format('H:i'),
                    'B_payment_status' => $firstBooking->B_payment_status,
                    'booking_status'   => $firstBooking->booking_status,
                    'preparation_estimated_at' => $firstBooking->preparation_estimated_at,
                    'preparation_started_at' => $firstBooking->preparation_started_at,
                    'ready_at' => $firstBooking->ready_at,
                    'guest_arrived_at' => $firstBooking->guest_arrived_at,
                    'preparation_started_at' => $firstBooking->preparation_started_at,
                    'transfer_requested_at' => $firstBooking->transfer_requested_at,
                    'customer_arrival_reported_at' => $firstBooking->customer_arrival_reported_at,
                    'customer_leave_reported_at' => $firstBooking->customer_leave_reported_at,
                    'served_at' => $firstBooking->served_at,
                    'guest_left_at' => $firstBooking->guest_left_at,
                    'table_ready_at' => $firstBooking->table_ready_at,
                    'delivery_transfer_deadline_at' => $transferDeadline?->toIso8601String(),
                    // All table numbers for this order
                    'table_numbers'    => $bookingRows->pluck('table_number')->sort()->values(),
                ] : null,
                'booking_delivery_transfer' => $transfer && !$delivery ? [
                    'transfer_id' => $transfer->transfer_id,
                    'status' => $transfer->status,
                    'address' => $transfer->address,
                    'deadline_at' => $transfer->deadline_at?->toIso8601String(),
                    'decision_reason' => $transfer->decision_reason,
                    'request_reason' => $transfer->request_reason,
                    'estimated_delivery_start_at' => $transfer->estimated_delivery_start_at,
                    'estimated_arrival_at' => $transfer->estimated_arrival_at,
                ] : null,
                'delivery' => $delivery ? [
                    'delivery_id'      => $delivery->delivery_id,
                    'address'          => $delivery->address,
                    'D_payment_status' => $delivery->D_payment_status,
                    'delivery_status'  => $delivery->delivery_status,
                    'estimated_duration_minutes' => $delivery->estimated_duration_minutes,
                    'preferred_delivery_time' => $delivery->preferred_delivery_time,
                    'paid_at'      => $delivery->paid_at,
                    'cooking_at' => $delivery->cooking_at,
                    'ship_at' => $delivery->ship_at,
                    'preparation_estimated_at' => $delivery->preparation_estimated_at,
                    'preparation_started_at' => $delivery->preparation_started_at,
                    'ready_at' => $delivery->ready_at,
                    'handoff_at' => $delivery->handoff_at,
                    'delivery_started_at'     => $delivery->delivery_started_at,
                    'estimated_completion_at' => $delivery->estimated_completion_at,
                ] : null,
                'items' => $order->items->map(fn ($item) => [
                    'dish_id'    => $item->dish_id,
                    'dish_name'  => $item->dish?->dish_name,
                    'dish_name_en' => $item->dish?->dish_name_en,
                    'quantity'   => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'price_tier' => $item->price_tier,
                    'has_price_options' => $item->dish?->priceProfile !== null,
                ]),
            ];
        })->filter()->values();

        return response()->json(['data' => $data]);
    }
}
