<?php

namespace App\Services;

use App\Models\Order;
use App\Models\SaleOffEvent;
use App\Models\User;
use InvalidArgumentException;
use RuntimeException;

class CustomerChatbotTools
{
    public const GET_ACTIVE_PROMOTIONS = 'get_active_promotions';
    public const GET_MY_ORDERS = 'get_my_orders';

    /**
     * @return array<string, mixed>
     */
    public function invoke(string $toolName, mixed $arguments, User $authenticatedUser): array
    {
        if ($arguments instanceof \stdClass) {
            $arguments = get_object_vars($arguments);
        }
        if (!is_array($arguments)) {
            throw new InvalidArgumentException('Tool arguments must be an object.');
        }

        return match ($toolName) {
            self::GET_ACTIVE_PROMOTIONS => $arguments === [] ? $this->getActivePromotions() : throw new InvalidArgumentException('Tool arguments must be empty.'),
            self::GET_MY_ORDERS => $this->getMyOrders($authenticatedUser, $arguments),
            default => throw new InvalidArgumentException('Unknown customer chatbot tool.'),
        };
    }

    /**
     * Return a bounded, customer-safe snapshot of this authenticated customer's
     * orders. The model may match the customer's description, but cannot
     * choose another user's records or request staff-only fields.
     *
     * @return array{orders: list<array<string, mixed>>, has_more: bool}
     */
    private function getMyOrders(User $authenticatedUser, array $arguments): array
    {
        if (!$authenticatedUser->exists || $authenticatedUser->getKey() === null) {
            throw new RuntimeException('Authenticated customer is unavailable.');
        }

        if (array_diff(array_keys($arguments), ['invoice_code']) !== []) {
            throw new InvalidArgumentException('Unsupported order lookup argument.');
        }
        $invoiceCode = $arguments['invoice_code'] ?? null;
        if ($invoiceCode !== null && (!is_string($invoiceCode) || preg_match('/\A[A-Za-z0-9-]{1,40}\z/', $invoiceCode) !== 1)) {
            throw new InvalidArgumentException('Invalid invoice code.');
        }

        $orders = Order::query()
            ->where('user_id', $authenticatedUser->getKey())
            ->when($invoiceCode !== null, fn ($query) => $query->whereHas('bill', fn ($bill) => $bill->where('bill_id', $invoiceCode)))
            ->with(['bill', 'items.dish.priceProfile', 'bookings', 'delivery'])
            ->orderByDesc('created_at')
            ->limit($invoiceCode !== null ? 2 : 31)
            ->get();
        $hasMore = $invoiceCode === null && $orders->count() > 30;
        $orders = $invoiceCode !== null ? $orders->take(1) : $orders->take(30);
        return [
            'orders' => $orders->map(function (Order $order): array {
                $bill = $order->bill;
                $booking = $order->bookings->first();
                $delivery = $order->delivery;
                $isPaid = $bill !== null && $bill->payment_method !== null && $bill->payment_method !== 'unpaid';

                return [
                    'invoice_code' => $bill?->bill_id,
                    'customer_order_number' => $order->order_stt,
                    'order_type' => $order->isBooking() ? 'booking_table' : ($order->isDelivery() ? 'delivery' : 'unknown'),
                    'ordered_at' => $order->created_at?->toIso8601String(),
                    'payment_status' => $isPaid ? 'paid' : 'unpaid',
                    'subtotal' => (float) $order->subtotal_price,
                    'discount_percentage' => $bill?->sale_off_percentage !== null ? (float) $bill->sale_off_percentage : null,
                    'discounted_total' => (float) ($bill?->sale_off_total_price ?? $order->subtotal_price),
                    'discount_amount' => $bill?->sale_off_total_price !== null
                        ? round(max(0, (float) $order->subtotal_price - (float) $bill->sale_off_total_price), 2)
                        : 0,
                    'paid_amount' => $isPaid
                        ? (float) $bill->total_price
                        : null,
                    'payment_method' => $bill?->payment_method,
                    'items' => $order->items->map(fn ($item): array => [
                        'dish' => $item->dish?->dish_name,
                        'dish_en' => $item->dish?->dish_name_en,
                        'quantity' => (int) $item->quantity,
                        'unit_price' => (float) $item->unit_price,
                        'price_tier' => $item->price_tier,
                        'has_price_options' => $item->dish?->priceProfile !== null,
                    ])->all(),
                    'booking' => $booking ? [
                        'date' => $booking->booking_date?->format('Y-m-d'),
                        'arrival_time' => substr((string) $booking->start_time, 0, 5),
                        'end_time' => substr((string) $booking->end_time, 0, 5),
                        'table_numbers' => $order->bookings->pluck('table_number')->filter()->sort()->values()->all(),
                        'guest_count' => $order->guest_count,
                        'seating_together' => $order->seating_together,
                        'status' => $booking->booking_status,
                    ] : null,
                    'delivery' => $delivery ? [
                        'preferred_arrival_time' => $delivery->preferred_delivery_time,
                        'preparation_at' => $delivery->cooking_at?->toIso8601String(),
                        'dispatch_at' => $delivery->ship_at?->toIso8601String(),
                        'estimated_arrival_at' => $delivery->estimated_completion_at?->toIso8601String(),
                        'status' => $delivery->delivery_status,
                    ] : null,
                ];
            })->values()->all(),
            'has_more' => $hasMore,
        ];
    }

    /** @return array{promotions: list<array<string, mixed>>, upcoming_this_month: list<array<string, mixed>>, range_note: string} */
    private function getActivePromotions(): array
    {
        $timezone = 'Asia/Ho_Chi_Minh';
        $now = now($timezone);
        $monthEnd = $now->copy()->endOfMonth();
        $eventFields = ['name', 'sale_off_percentage', 'start_time', 'end_time'];
        $promotions = SaleOffEvent::query()
            ->where('start_time', '<=', $now)->where('end_time', '>=', $now)
            ->orderBy('start_time')->get($eventFields);
        $upcoming = SaleOffEvent::query()
            ->where('start_time', '>', $now)->where('start_time', '<=', $monthEnd)
            ->orderBy('start_time')->limit(10)->get($eventFields);
        $presentEvent = static function (SaleOffEvent $event) use ($timezone): array {
            $startsAt = $event->start_time->copy()->setTimezone($timezone);
            $endsAt = $event->end_time->copy()->setTimezone($timezone);
            return [
                'name' => $event->name,
                'discount_percent' => (float) $event->sale_off_percentage,
                'starts_at' => $startsAt->toIso8601String(),
                'ends_at' => $endsAt->toIso8601String(),
                'starts_weekday' => $startsAt->englishDayOfWeek,
            ];
        };

        return [
            'promotions' => $promotions->map($presentEvent)->values()->all(),
            'upcoming_this_month' => $upcoming->map($presentEvent)->values()->all(),
            'range_note' => 'Upcoming events are listed through ' . $monthEnd->toDateString()
                . ' inclusive (Asia/Ho_Chi_Minh); events starting after this date are not included.',
        ];
    }

}
