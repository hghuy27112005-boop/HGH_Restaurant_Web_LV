<?php

namespace App\Http\Controllers;

use App\Services\GeminiChatbotService;
use App\Services\SeatingPlanner;
use App\Models\Order;
use App\Support\PreferredLanguage;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SeatingController extends Controller
{
    private function context(Request $request): array
    {
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|after_or_equal:today|before_or_equal:' . now()->addDays(60)->format('Y-m-d'),
            'start_time' => 'required|date_format:H:i', 'end_time' => 'required|date_format:H:i',
            'guest_count' => 'required|integer|min:1|max:40', 'together' => 'required|boolean',
            'floor' => 'nullable|integer|between:0,3', 'floor_mode' => 'required|in:prefer,required',
            'preferred_type_id' => 'nullable|integer|exists:table_types,table_type_id', 'priority' => 'required|in:fit,fewest',
            'preferred_capacity' => 'nullable|integer|exists:table_types,capacity',
            'order_id' => 'nullable|string|max:30',
            'portion_count' => 'sometimes|integer|min:0|max:500',
            'tables' => 'sometimes|array|min:1|max:3', 'tables.*' => 'integer|distinct|exists:restaurant_tables,table_number',
        ]);
        $lang = PreferredLanguage::fromRequest($request);
        foreach (['guest_count', 'floor', 'preferred_type_id', 'preferred_capacity'] as $key) {
            if (isset($data[$key])) $data[$key] = (int) $data[$key];
        }
        $data['together'] = (bool) $data['together'];
        $start = \Carbon\Carbon::parse($data['date'] . ' ' . $data['start_time']);
        $end = \Carbon\Carbon::parse($data['date'] . ' ' . $data['end_time']);
        $portionCount = (int) ($data['portion_count'] ?? 0);
        if (!empty($data['order_id'])) {
            $order = Order::with('items')->whereKey($data['order_id'])
                ->where('user_id', $request->user()->user_id)
                ->where('order_type', 'booking_table')->firstOrFail();
            $portionCount = (int) $order->items->sum('quantity');
        }
        $prepMinutes = \App\Models\Delivery::preparationMinutesForPortions($portionCount);
        if ($portionCount === 0) $prepMinutes = 0;
        $earliestArrival = \App\Models\Delivery::earliestBookingArrivalForDateAt(now(), $data['date'], $prepMinutes);
        if ($data['start_time'] < '07:00' || $data['end_time'] > '22:00' || $end->lessThanOrEqualTo($start)
            || $start->diffInMinutes($end) > 90 || $start->lt($earliestArrival)) {
            $message = $lang === 'en'
                ? "Choose an arrival time with at least {$prepMinutes} minutes for estimated preparation, within 07:00–22:00 and up to 90 minutes."
                : "Chọn giờ đến đủ {$prepMinutes} phút chuẩn bị dự tính, trong 07:00–22:00 và tối đa 90 phút.";
            throw ValidationException::withMessages(['date' => $message]);
        }
        $exclude = null;
        if (!empty($data['order_id'])) {
            $exclude = Order::whereKey($data['order_id'])->where('user_id', $request->user()->user_id)->value('order_id');
            abort_unless($exclude, 403);
        }
        $data['order_id'] = $exclude;
        return $data;
    }

    public function suggestions(Request $request, SeatingPlanner $planner)
    {
        $data = $this->context($request);
        $occupied = $planner->occupied($data['date'], $data['start_time'], $data['end_time'], $data['order_id']);
        return response()->json(['suggestions' => $planner->suggest($data, $occupied), 'occupied_tables' => $occupied, 'checked_at' => now()->toIso8601String()]);
    }

    public function review(Request $request, SeatingPlanner $planner, GeminiChatbotService $gemini)
    {
        $data = $this->context($request);
        $request->validate(['tables' => 'required|array|min:1|max:3']);
        $occupied = $planner->occupied($data['date'], $data['start_time'], $data['end_time'], $data['order_id']);
        $review = $planner->reviewSelection($data['tables'], $data, $occupied);
        $snapshot = [
            'date' => $data['date'], 'start_time' => $data['start_time'], 'end_time' => $data['end_time'],
            'guest_count' => $data['guest_count'], 'together' => $data['together'],
            'required_floor' => $data['floor_mode'] === 'required' ? ($data['floor'] ?? null) : null,
            'selected_tables' => array_map('intval', $data['tables']),
            'tables' => \App\Models\RestaurantTable::where('is_active', true)->with('tableType')->orderBy('table_number')->get()->map(fn ($table) => [
                'number' => $table->table_number, 'capacity' => $table->tableType?->capacity, 'type_id' => $table->table_type_id, 'floor' => $table->floor,
                'area' => $table->zone_code, 'available' => !in_array($table->table_number, $occupied, true),
            ])->all(),
            'alternatives' => $review['alternatives'],
        ];
        // Cache only identical public seating snapshots; live availability is read on every request.
        $ai = \Illuminate\Support\Facades\Cache::remember('seating-review:' . hash('sha256', json_encode($snapshot)), now()->addSeconds(30),
            fn () => $gemini->reviewSeatingSelection($snapshot, $review['allowed']));
        if ($ai !== null && $ai['recommended_option_id'] !== null) {
            $index = $ai['recommended_option_id'];
            $preferred = $review['alternatives'][$index];
            unset($review['alternatives'][$index]);
            array_unshift($review['alternatives'], $preferred);
        }
        return response()->json($review + ['ai_reviewed' => $ai !== null, 'occupied_tables' => $occupied, 'checked_at' => now()->toIso8601String()]);
    }
}
