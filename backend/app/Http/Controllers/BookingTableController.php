<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\BookingTable;
use App\Models\RestaurantTable;
use App\Models\Bill;
use App\Models\Delivery;
use App\Models\RefundRequest;
use App\Services\OrderCodeGenerator;
use App\Support\PreferredLanguage;

class BookingTableController extends Controller
{
    public function customerPresence(Request $request, string $orderId)
    {
        $data = $request->validate(['action' => 'required|in:arrived,wants_to_leave']);
        $rows = BookingTable::where('order_id', $orderId)->orderBy('booking_id')->get();
        if ($rows->isEmpty()) return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en' ? 'Booking not found.' : 'Không tìm thấy đặt bàn.'], 404);
        if ((int) $rows->first()->order?->user_id !== (int) $request->user()->user_id) abort(403);
        return DB::transaction(function () use ($data, $request, $orderId) {
            $locked = BookingTable::where('order_id', $orderId)->orderBy('booking_id')->lockForUpdate()->get();
            $first = $locked->first();
            if ($first->B_payment_status !== 'paid' || !in_array($first->booking_status, ['scheduled', 'preparing', 'prepared', 'diner_arrived', 'dining'], true)) {
                return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en' ? 'This booking cannot accept a presence update.' : 'Đặt bàn này hiện không nhận cập nhật tình trạng khách đến.'], 409);
            }
            $at = now();
            if ($data['action'] === 'arrived') {
                if ($first->booking_date->toDateString() !== $at->toDateString()) return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en' ? 'Arrival can only be reported on the booking date.' : 'Chỉ có thể báo đã đến trong ngày đặt bàn.'], 422);
                if ($first->customer_arrival_reported_at) return response()->json(['status' => 'success']);
                foreach ($locked as $row) { $row->customer_arrival_reported_at = $at; $row->save(); }
            } else {
                if (!$first->guest_arrived_at) return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en' ? 'The restaurant must confirm your arrival first.' : 'Nhà hàng cần xác nhận khách đã đến trước.'], 409);
                if ($first->customer_leave_reported_at) return response()->json(['status' => 'success']);
                foreach ($locked as $row) {
                    $row->customer_leave_reported_at = $at;
                    if (!$row->ready_at) $row->booking_status = 'guest_left';
                    $row->save();
                }
            }
            return response()->json(['status' => 'success']);
        });
    }
    /**
     * Check if tables overlap with existing paid/active bookings
     */
    public function checkMultiOverlap(Request $request)
    {
        try {
            $date = $request->date;
            $maxDate = now()->addDays(60)->format('Y-m-d');
            if ($date > $maxDate) {
                return response()->json(['status' => 'error', 'message' => 'Bạn chỉ có thể đặt bàn trong vòng 60 ngày tới!'], 422);
            }

            $startTime = $request->start_time;
            $endTime = $request->end_time;
            $tables = $request->tables;
            $excludeOrderId = $request->order_id;

            if (!$tables || !is_array($tables)) {
                return response()->json(['status' => 'success']);
            }

            foreach ($tables as $num) {
                $table = RestaurantTable::where('is_active', true)->where('table_number', (int) $num)->first();
                if (!$table) return response()->json(['status' => 'error', 'message' => 'Bàn số ' . $num . ' không còn hoạt động.'], 422);
                $overlap = DB::table('booking_tables')
                    ->join('bills', 'booking_tables.order_id', '=', 'bills.order_id')
                    ->where(fn ($query) => $query->where('booking_tables.restaurant_table_id', $table->restaurant_table_id)->orWhere(fn ($legacy) => $legacy->whereNull('booking_tables.restaurant_table_id')->where('booking_tables.table_number', (int) $num)))
                    ->whereNotIn('booking_tables.booking_status', BookingTable::persistedStatuses(['cancelled', 'converted_to_delivery', 'compensated', 'completed', 'guest_left', 'no_show', 'rejected']))
                    ->where('booking_tables.booking_date', $date)
                    ->when($excludeOrderId, function ($query) use ($excludeOrderId) {
                        $query->where('booking_tables.order_id', '!=', $excludeOrderId);
                    })
                    ->whereRaw("booking_tables.start_time < ? AND booking_tables.end_time > ?", [$endTime, $startTime])
                    ->first();

                if ($overlap) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Bàn số ' . $num . ' đã được đặt trong khoảng thời gian này, vui lòng chọn bàn khác hoặc đổi thời gian.'
                    ], 422);
                }
            }
    
            return response()->json(['status' => 'success']);
        } catch (\Exception $e) {
            report($e);
            return response()->json(['status' => 'error', 'code' => 'booking_conflict_check_failed', 'message' => 'Không thể kiểm tra lịch đặt bàn lúc này.'], 500);
        }
    }

    /**
     * Trả về danh sách số bàn đã bị đặt (chưa hủy) trong 1 khung ngày/giờ cụ thể.
     * Dùng để tô xám/khóa các ô bàn ở bước chọn bàn, giúp khách thấy ngay bàn nào
     * đã có người đặt mà không cần bấm thử từng bàn.
     */
    public function getOccupiedTables(Request $request)
    {
        try {
            $date = $request->date;
            $startTime = $request->start_time;
            $endTime = $request->end_time;
            $excludeOrderId = $request->order_id;

            $occupiedIds = DB::table('booking_tables')
                ->join('bills', 'booking_tables.order_id', '=', 'bills.order_id')
                ->join('restaurant_tables as rt', 'rt.restaurant_table_id', '=', 'booking_tables.restaurant_table_id')
                ->where('booking_tables.booking_date', $date)
                ->where('rt.is_active', true)
                ->whereNotIn('booking_tables.booking_status', BookingTable::persistedStatuses(['cancelled', 'converted_to_delivery', 'compensated', 'completed', 'guest_left', 'no_show', 'rejected']))
                ->when($excludeOrderId, function ($query) use ($excludeOrderId) {
                    $query->where('booking_tables.order_id', '!=', $excludeOrderId);
                })
                ->whereRaw("booking_tables.start_time < ? AND booking_tables.end_time > ?", [$endTime, $startTime])
                ->pluck('rt.table_number');
            $legacyOccupied = DB::table('booking_tables')
                ->join('bills', 'booking_tables.order_id', '=', 'bills.order_id')
                ->whereNull('booking_tables.restaurant_table_id')
                ->whereIn('booking_tables.table_number', RestaurantTable::where('is_active', true)->select('table_number'))
                ->where('booking_tables.booking_date', $date)
                ->whereNotIn('booking_tables.booking_status', BookingTable::persistedStatuses(['cancelled', 'converted_to_delivery', 'compensated', 'completed', 'guest_left', 'no_show', 'rejected']))
                ->when($excludeOrderId, fn ($query) => $query->where('booking_tables.order_id', '!=', $excludeOrderId))
                ->whereRaw("booking_tables.start_time < ? AND booking_tables.end_time > ?", [$endTime, $startTime])
                ->pluck('booking_tables.table_number');
            $occupied = $occupiedIds->merge($legacyOccupied)->unique()->values();

            return response()->json(['status' => 'success', 'occupied_tables' => $occupied]);
        } catch (\Exception $e) {
            report($e);
            return response()->json(['status' => 'error', 'code' => 'table_availability_check_failed', 'message' => 'Không thể kiểm tra bàn trống lúc này.'], 500);
        }
    }

    /** Public, read-only availability lookup for the customer information page. */
    public function getPublicOccupiedTables(Request $request)
    {
        $validated = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'start_time' => 'required|date_format:H:i:s',
            'end_time' => 'required|date_format:H:i:s|after:start_time',
        ]);

        $occupied = DB::table('booking_tables')
            ->join('bills', 'booking_tables.order_id', '=', 'bills.order_id')
            ->leftJoin('restaurant_tables as rt', 'rt.restaurant_table_id', '=', 'booking_tables.restaurant_table_id')
            ->where('booking_tables.booking_date', $validated['date'])
            ->whereNotIn('booking_tables.booking_status', BookingTable::persistedStatuses(['cancelled', 'converted_to_delivery', 'compensated', 'completed', 'guest_left', 'no_show', 'rejected']))
            ->where('booking_tables.B_payment_status', 'paid')
            ->whereRaw('booking_tables.start_time < ? AND booking_tables.end_time > ?', [$validated['end_time'], $validated['start_time']])
            ->where(function ($query) {
                $query->where(function ($linked) {
                    $linked->whereNotNull('booking_tables.restaurant_table_id')
                        ->where('rt.is_active', true);
                })->orWhere(function ($legacy) {
                    $legacy->whereNull('booking_tables.restaurant_table_id')
                        ->whereIn('booking_tables.table_number', RestaurantTable::where('is_active', true)->select('table_number'));
                });
            })
            ->selectRaw('COALESCE(rt.table_number, booking_tables.table_number) as table_number')
            ->distinct()
            ->pluck('table_number')
            ->map(fn ($number) => (int) $number)
            ->values();

        return response()->json(['status' => 'success', 'occupied_tables' => $occupied])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

        /**
     * Khách hủy đơn đặt bàn đã thanh toán qua VNPay theo quy trình yêu cầu hoàn tiền.
     * Điều kiện: đã thanh toán và bếp chưa xác nhận bắt đầu chuẩn bị.
     */
    public function modify(Request $request)
    {
        $validated = $request->validate([
            'order_id' => 'required|string',
            'tables' => 'required|array|min:1|max:3',
            'tables.*' => 'integer|distinct|exists:restaurant_tables,table_number',
            'guest_count' => 'sometimes|integer|min:1|max:40',
            'together' => 'required_with:guest_count|boolean',
            'required_floor' => 'nullable|integer|between:0,3',
            'start_date' => 'required|date_format:Y-m-d|after_or_equal:today|before_or_equal:' . now()->addDays(60)->format('Y-m-d'),
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i',
        ], [
            'tables.min' => 'Vui lòng chọn ít nhất 1 bàn.',
            'tables.max' => 'Chỉ được đặt tối đa 3 bàn.',
            'tables.*.distinct' => 'Danh sách bàn bị trùng.',
            'tables.*.exists' => 'Số bàn không hợp lệ.',
            'start_date.after_or_equal' => 'Không thể chuyển sang ngày trong quá khứ.',
            'start_date.before_or_equal' => 'Bạn chỉ có thể đặt bàn trong vòng 60 ngày tới.',
            'start_time.date_format' => 'Giờ đến không hợp lệ.',
            'end_time.date_format' => 'Giờ về không hợp lệ.',
        ]);

        $startDate = $validated['start_date'];
        $startTime = $validated['start_time'];
        $endTime = $validated['end_time'];

        // Scope the booking to its owner and type before reading its items or
        // using it to calculate preparation time.
        $order = Order::with('items')
            ->where('order_id', $validated['order_id'])
            ->where('order_type', 'booking_table')
            ->where('user_id', $request->user()->user_id)
            ->first();
        if (!$order) return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en' ? 'You are not authorized to access this order.' : 'Bạn không có quyền truy cập đơn hàng này.'], 403);
        $currentBookings = BookingTable::where('order_id', $order->order_id)->get();
        if ($currentBookings->isEmpty() || $currentBookings->contains(fn ($row) => !in_array($row->booking_status, ['waiting_approval', 'scheduled'], true) || $row->B_payment_status !== 'paid') || $order->stock_deducted_at !== null) {
            return response()->json(['message' => 'Không thể chỉnh sửa đơn hàng ở trạng thái này'], 400);
        }

        // Kiểm tra khung giờ ở backend, giống BillController::store: 07:00-22:00, tối đa 90 phút
        [$sH, $sM] = array_map('intval', explode(':', $startTime));
        [$eH, $eM] = array_map('intval', explode(':', $endTime));
        $startMinutes = $sH * 60 + $sM;
        $endMinutes = $eH * 60 + $eM;

        if ($startMinutes < 7 * 60 || $endMinutes > 22 * 60) {
            return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en'
                ? 'Booking times must be within 07:00–22:00.'
                : 'Giờ đặt bàn phải nằm trong khung 07:00 - 22:00.'], 422);
        }
        if ($endMinutes <= $startMinutes) {
            return response()->json(['message' => 'Giờ về phải sau giờ đến.'], 422);
        }
        if ($endMinutes - $startMinutes > 90) {
            return response()->json(['message' => 'Chỉ được đặt bàn tối đa 90 phút.'], 422);
        }

        $endDateTime = \Carbon\Carbon::parse($startDate . ' ' . $endTime);
        $closingAt = \Carbon\Carbon::parse($startDate . ' 22:00');
        if ($endDateTime->gt($closingAt)) {
            return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en'
                ? 'The booking must end by the restaurant closing time, 22:00.'
                : 'Giờ về phải trước giờ đóng cửa của nhà hàng, 22:00.'], 422);
        }

        $newStartsAt = \Carbon\Carbon::parse($startDate . ' ' . $startTime);
        $hasPreorder = $order->items->isNotEmpty();
        $requiredPrep = $hasPreorder ? Delivery::preparationMinutesForOrder($order) : 0;
        $earliestStart = Delivery::earliestBookingArrivalForDateAt(now(), $startDate, $hasPreorder ? $requiredPrep : 0);
        if ($newStartsAt->lt($earliestStart)) {
            return response()->json([
                'code' => 'booking_preparation_time_too_early',
                'earliest_start_at' => $earliestStart->toIso8601String(),
                'preparation_minutes' => $requiredPrep,
                'message' => PreferredLanguage::fromRequest($request) === 'en'
                    ? "Preordered dishes need about {$requiredPrep} minutes to prepare. Choose an arrival time no earlier than {$earliestStart->format('H:i d/m/Y')}."
                    : "Món đặt trước cần khoảng {$requiredPrep} phút chuẩn bị. Vui lòng chọn giờ đến từ {$earliestStart->format('H:i d/m/Y')} trở đi.",
            ], 422);
        }

        $newTables = collect($validated['tables'])->map(fn ($t) => (int) $t)->sort()->values()->all();
        $tableRecords = \App\Models\RestaurantTable::where('is_active', true)->whereIn('table_number', $newTables)->get()->keyBy('table_number');
        if ($tableRecords->count() !== count($newTables)) return response()->json(['message' => 'Một hoặc nhiều bàn đã ngừng phục vụ. Vui lòng chọn lại.'], 422);
        $newTableIds = $tableRecords->pluck('restaurant_table_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $guestCount = $validated['guest_count'] ?? $order->guest_count;
        $together = $validated['together'] ?? $order->seating_together;
        if ($guestCount !== null) $guestCount = (int) $guestCount;
        $together = (bool) $together;
        if ($guestCount !== null) {
            app(\App\Services\SeatingPlanner::class)->assertEfficientSelection($newTables, ['guest_count' => $guestCount, 'together' => $together, 'date' => $startDate, 'start_time' => $startTime, 'end_time' => $endTime, 'order_id' => $order->order_id, 'required_floor' => $validated['required_floor'] ?? null], \App\Support\PreferredLanguage::fromRequest($request));
        }

        DB::beginTransaction();
        try {
            $user = \App\Models\User::whereKey($request->user()->getKey())->lockForUpdate()->first();
            $user->refreshWeeklyAttempts();

            $rows = BookingTable::where('order_id', $order->order_id)
                ->orderBy('table_number')
                ->lockForUpdate()
                ->get();
            $lockedOrder = Order::where('order_id', $validated['order_id'])
                ->where('order_type', 'booking_table')
                ->where('user_id', $user->user_id)
                ->lockForUpdate()
                ->first();
            if (!$lockedOrder || $rows->isEmpty() || $rows->contains(fn ($row) => !in_array($row->booking_status, ['waiting_approval', 'scheduled'], true) || $row->B_payment_status !== 'paid') || $lockedOrder->stock_deducted_at !== null) {
                DB::rollBack();
                return response()->json(['message' => 'Không thể chỉnh sửa đơn hàng ở trạng thái này'], 400);
            }
            $lockedOrder->load('items');
            $order = $lockedOrder;
            $tableRecords = \App\Models\RestaurantTable::where('is_active', true)->whereIn('table_number', $newTables)->lockForUpdate()->get()->keyBy('table_number');
            if ($tableRecords->count() !== count($newTables)) {
                DB::rollBack();
                return response()->json(['message' => 'Một hoặc nhiều bàn đã ngừng phục vụ. Vui lòng chọn lại.'], 422);
            }

            if ($rows->isEmpty()) {
                DB::rollBack();
                return response()->json(['message' => 'Không tìm thấy thông tin đặt bàn'], 404);
            }

            $first = $rows->first();

            if ($rows->contains(fn ($r) => !in_array($r->booking_status, ['waiting_approval', 'scheduled'], true) || $r->B_payment_status !== 'paid') || $lockedOrder->stock_deducted_at !== null) {
                DB::rollBack();
                return response()->json(['message' => 'Không thể chỉnh sửa đơn hàng ở trạng thái này'], 400);
            }

            // Preparation estimates guide scheduling; editing stays available until the kitchen
            // actually confirms start and consumes the order's reserved stock.
            $newArrival = \Carbon\Carbon::parse($startDate . ' ' . $startTime);
            $requiredPrep = Delivery::preparationMinutesForOrder($order);
            $earliestStart = Delivery::earliestBookingArrivalForDateAt(now(), $startDate, $order->items->isNotEmpty() ? $requiredPrep : 0);
            if ($order->items()->exists() && $newArrival->lt($earliestStart)) {
                DB::rollBack();
                return response()->json([
                    'code' => 'booking_preparation_time_too_early',
                    'earliest_start_at' => $earliestStart->toIso8601String(),
                    'preparation_minutes' => $requiredPrep,
                    'message' => PreferredLanguage::fromRequest($request) === 'en'
                        ? "Preordered dishes need about {$requiredPrep} minutes to prepare. Choose an arrival time no earlier than {$earliestStart->format('H:i d/m/Y')}."
                        : "Món đặt trước cần khoảng {$requiredPrep} phút chuẩn bị. Vui lòng chọn giờ đến từ {$earliestStart->format('H:i d/m/Y')} trở đi.",
                ], 422);
            }

            if ($blocked = $user->modifyBlockedReason($order->order_id)) {
                DB::rollBack();
                return response()->json($blocked, 422);
            }

            $oldTableIds = $rows->map(function ($row) use ($tableRecords) {
                if ($row->restaurant_table_id !== null) return (int) $row->restaurant_table_id;
                return (int) ($tableRecords->get((int) $row->table_number)?->restaurant_table_id ?? 0);
            })->sort()->values()->all();
            $oldDate = $first->booking_date->format('Y-m-d');
            $oldStart = substr((string) $first->start_time, 0, 5);
            $oldEnd = substr((string) $first->end_time, 0, 5);

            if ($oldTableIds === $newTableIds && $oldDate === $startDate && $oldStart === $startTime && $oldEnd === $endTime && $guestCount === $order->guest_count && $together === $order->seating_together) {
                DB::rollBack();
                return response()->json(['message' => 'Không có thông tin nào thay đổi so với đơn hiện tại.'], 422);
            }

            // Kiểm tra bàn trống (bỏ qua chính đơn này). DB còn có ràng buộc chống trùng làm chốt cuối (23P01).
            foreach ($newTables as $tableNumber) {
                $tableId = $tableRecords->get($tableNumber)->restaurant_table_id;
                $conflict = DB::table('booking_tables')
                    ->where(fn ($query) => $query->where('restaurant_table_id', $tableId)->orWhere(fn ($legacy) => $legacy->whereNull('restaurant_table_id')->where('table_number', $tableNumber)))
                    ->whereNotIn('booking_status', BookingTable::persistedStatuses(['cancelled', 'converted_to_delivery', 'compensated', 'completed', 'guest_left', 'no_show', 'rejected']))
                    ->where('booking_date', $startDate)
                    ->where('order_id', '!=', $order->order_id)
                    ->whereRaw('start_time < ? AND end_time > ?', [$endTime, $startTime])
                    ->exists();

                if ($conflict) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Bàn số ' . $tableNumber . ' đã được đặt trong khoảng thời gian này, vui lòng chọn bàn khác hoặc đổi thời gian.',
                    ], 422);
                }
            }

            // Kho: nhả giữ chỗ / trả hàng lên kệ của lịch cũ, cập nhật các dòng bàn, rồi ghi kho theo lịch mới.
            if ($lockedOrder->stock_deducted_at !== null) {
                DB::rollBack();
                return response()->json(['message' => 'Bếp đã bắt đầu chuẩn bị, không thể sửa đơn.'], 409);
            }
            if ($guestCount !== null) {
                app(\App\Services\SeatingPlanner::class)->assertEfficientSelection($newTables, ['guest_count' => $guestCount, 'together' => $together, 'date' => $startDate, 'start_time' => $startTime, 'end_time' => $endTime, 'order_id' => $order->order_id, 'required_floor' => $validated['required_floor'] ?? null], \App\Support\PreferredLanguage::fromRequest($request), true);
                $lockedOrder->forceFill(['guest_count' => $guestCount, 'seating_together' => $together])->save();
            }
            if ($lockedOrder->items()->exists()) {
                \App\Models\Stock::releaseReservationForOrder($lockedOrder, 'booking_schedule_changed', (int) $user->user_id);
            }

            // Bàn còn trong danh sách mới: giữ dòng, chỉ đổi ngày giờ. Bàn bị bỏ: gán sang bàn mới
            // (hoặc xóa nếu thừa). Bàn mới còn dư: tạo dòng mới. Giữ nguyên booking_id/booking_stt của đơn.
            $payload = [
                'booking_date' => $startDate,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'preparation_estimated_at' => $order->items->isNotEmpty()
                    ? $newArrival->copy()->subMinutes($requiredPrep)
                    : null,
            ];
            $remainingTables = $tableRecords->all();

            foreach ($rows as $row) {
                $sameNumber = (int) $row->table_number;
                $sameTable = $tableRecords->has($sameNumber)
                    && ($row->restaurant_table_id === null || (int) $row->restaurant_table_id === (int) $tableRecords->get($sameNumber)->restaurant_table_id);
                if ($sameTable) {
                    $target = $tableRecords->get($sameNumber);
                    $row->update($payload + ['restaurant_table_id' => $target->restaurant_table_id]);
                    unset($remainingTables[$sameNumber]);
                } elseif (!empty($remainingTables)) {
                    $nextNumber = array_key_first($remainingTables);
                    $target = $remainingTables[$nextNumber];
                    $row->update($payload + ['table_number' => $nextNumber, 'restaurant_table_id' => $target->restaurant_table_id]);
                    unset($remainingTables[$nextNumber]);
                } else {
                    $row->delete();
                }
            }

            if (!empty($remainingTables)) {
                $generator = new OrderCodeGenerator();
                // Use the same transaction-scoped lock as order and booking creation.
                DB::select('SELECT pg_advisory_xact_lock(6142026)');
                $prefix = \Carbon\Carbon::parse($startDate)->format('dmy') . '1';
                $maxSeq = (int) (BookingTable::where('booking_id', 'like', $prefix . '%')
                    ->selectRaw('MAX(CAST(RIGHT(booking_id, 3) AS INTEGER)) as max_seq')
                    ->value('max_seq') ?? 0);

                foreach ($remainingTables as $i => $tableRecord) {
                    BookingTable::create([
                        'booking_id' => $generator->generateBookingId($startDate, $maxSeq + $i + 1),
                        'booking_stt' => $first->booking_stt,
                        'order_id' => $order->order_id,
                        'table_number' => $tableRecord->table_number,
                        'restaurant_table_id' => $tableRecord->restaurant_table_id,
                        'booking_date' => $startDate,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                        'B_payment_status' => 'paid',
                        'booking_status' => $first->booking_status,
                    ]);
                }
            }

            try {
                if ($first->booking_status !== 'waiting_approval' && $lockedOrder->items()->exists()) {
                    \App\Models\Stock::reserveForOrder($lockedOrder, $startDate, (int) $user->user_id);
                }
            } catch (\App\Exceptions\StockUnavailableException $e) {
                DB::rollBack();
                return response()->json(
                    \App\Models\Stock::shortagePayload(['status' => 'insufficient', 'out_of_stock' => $e->issues]),
                    422
                );
            }

            $user->consumeModifyAttempt();

            DB::commit();

            return response()->json([
                'message' => 'Chỉnh sửa đơn đặt bàn thành công',
                'modify_attempts_left' => (int) $user->modify_attempts_left,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Illuminate\Database\QueryException $e) {
            DB::rollBack();
            if ($e->getCode() === '23P01') {
                return response()->json([
                    'code' => 'table_occupied',
                    'message' => 'Bàn bạn chọn đã bị chiếm dụng trong khung giờ này. Vui lòng chọn lại.',
                ], 422);
            }
            report($e);
            return response()->json(['code' => 'booking_request_failed', 'message' => 'Không thể xử lý yêu cầu đặt bàn lúc này.'], 500);
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);
            return response()->json(['code' => 'booking_request_failed', 'message' => 'Không thể xử lý yêu cầu đặt bàn lúc này.'], 500);
        }
    }
}
