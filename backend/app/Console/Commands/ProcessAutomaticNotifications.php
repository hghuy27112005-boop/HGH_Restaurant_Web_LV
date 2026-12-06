<?php

namespace App\Console\Commands;

use App\Mail\OrderNotificationMail;
use App\Mail\UserUnlockedMail;
use App\Models\BookingTable;
use App\Models\BookingDeliveryTransfer;
use App\Models\Delivery;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\UserNotificationService;
use App\Support\PreferredLanguage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ProcessAutomaticNotifications extends Command
{
    private const REVIEW_REMINDER_AFTER_MINUTES = 5;
    private const REVIEW_REMINDER_REPEAT_MINUTES = 15;

    protected $signature = 'notifications:process-automatic';

    protected $description = 'Xử lý mốc no-show đặt bàn, gửi nhắc đơn và mở khóa tài khoản đến hạn';

    public function handle(): int
    {
        $notifications = app(UserNotificationService::class);

        $this->sendBookingReminders($notifications);
        $this->sendKitchenPreparationReminders();
        $this->expireBookingDeliveryTransfers();
        $this->markBookingNoShows();
        $this->sendDispatcherWorkflowReminders();
        $this->sendUnlockNotifications($notifications);

        return self::SUCCESS;
    }

    private function markBookingNoShows(): void
    {
        $due = BookingTable::whereIn('booking_status', ['awaiting_review', 'confirmed', 'preparing'])
            ->where('B_payment_status', 'paid')->with('order.items')->get()->groupBy('order_id');
        foreach ($due as $orderId => $rows) {
            $first = $rows->first();
            $endAt = $first->startsAt()->setTimeFromTimeString((string) $first->end_time);
            if ($endAt->isFuture()) continue;
            \Illuminate\Support\Facades\DB::transaction(function () use ($orderId, $endAt) {
                $bookings = BookingTable::where('order_id', $orderId)->orderBy('booking_id')->lockForUpdate()->get();
                $order = \App\Models\Order::whereKey($orderId)->lockForUpdate()->first();
                if (!$order || $bookings->isEmpty() || $endAt->isFuture()
                    || $bookings->contains(fn ($booking) => !in_array($booking->booking_status, ['awaiting_review', 'confirmed', 'preparing'], true)
                        || ($booking->guest_arrived_at && $booking->customer_arrival_reported_at))) return;
                $previousState = $bookings->first()->booking_status;
                foreach ($bookings as $booking) { $booking->booking_status = 'no_show'; $booking->no_show_at = now(); $booking->save(); }
                if (!$order->stock_deducted_at) \App\Models\Stock::releaseReservationForOrder($order, 'booking_no_show_before_cooking');
                \App\Models\OrderWorkflowEvent::create(
                ['order_id' => $orderId, 'target_type' => 'booking', 'target_id' => $orderId, 'action' => 'automatic_no_show',
                        'from_state' => $previousState, 'to_state' => 'no_show', 'reason' => 'Booking end time passed without both customer and staff arrival confirmation.', 'actor_id' => null, 'created_at' => now()]
                );
            });
        }
    }

    /** Expire unaccepted transfer requests and restore the original booking state. */
    private function expireBookingDeliveryTransfers(): void
    {
        $transfers = BookingDeliveryTransfer::where('status', 'awaiting_dispatch')
            ->where('deadline_at', '<=', now())->orderBy('transfer_id')->get();
        foreach ($transfers as $candidate) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($candidate) {
                $transfer = BookingDeliveryTransfer::whereKey($candidate->transfer_id)->lockForUpdate()->first();
                if (!$transfer || $transfer->status !== 'awaiting_dispatch' || !$transfer->deadline_at?->lte(now())) return;
                $bookings = BookingTable::where('order_id', $transfer->order_id)->orderBy('booking_id')->lockForUpdate()->get();
                if ($bookings->isEmpty() || $bookings->contains(fn ($booking) => $booking->booking_status !== 'transfer_requested')) return;
                $previousStatus = $transfer->previous_booking_status ?: 'confirmed';
                foreach ($bookings as $booking) {
                    $booking->booking_status = $previousStatus;
                    $booking->save();
                }
                $transfer->status = 'expired';
                $transfer->reviewed_at = now();
                $transfer->decision_reason = 'Transfer request expired at the original booking end time.';
                $transfer->save();
                \App\Models\OrderWorkflowEvent::create([
                    'order_id' => $transfer->order_id, 'target_type' => 'booking_transfer',
                    'target_id' => (string) $transfer->transfer_id, 'action' => 'transfer_expired',
                    'from_state' => 'awaiting_dispatch', 'to_state' => 'expired',
                    'reason' => $transfer->decision_reason, 'actor_id' => null, 'created_at' => now(),
                ]);
            });
        }
    }

    /** Alert staff about missed booking end times and delivery ETAs without changing physical order states. */
    private function sendOverdueOrderReminders(): void
    {
        $staff = User::whereIn('role', ['admin', 'staff'])->get(['user_id', 'preferred_language']);
        if ($staff->isEmpty()) return;

        $bookings = BookingTable::where('B_payment_status', 'paid')
            ->whereIn('booking_status', ['confirmed', 'preparing', 'guest_arrived', 'served'])
            ->whereDate('booking_date', '<=', today())->get();
        foreach ($bookings as $booking) {
            $endAt = $booking->startsAt()->setTimeFromTimeString((string) $booking->end_time);
            if ($endAt->gt(now())) continue;
            $needsArrivalReview = in_array($booking->booking_status, ['confirmed', 'preparing'], true)
                && $booking->guest_arrived_at === null;
            $eventType = $needsArrivalReview ? 'booking_end_missed_reminder' : 'booking_end_overrun_reminder';
            foreach ($staff->filter(fn (User $user) => $user->hasOrderTaskPermission('kitchen')) as $user) {
                $english = $user->preferred_language === 'en';
                UserNotification::firstOrCreate(
                    ['event_key' => "{$eventType}:{$user->user_id}:{$booking->booking_id}:{$endAt->format('YmdHi')}"],
                    [
                        'user_id' => $user->user_id,
                        'type' => $eventType,
                        'title' => $needsArrivalReview
                            ? ($english ? 'Booking passed its scheduled end without arrival confirmation' : 'Đặt bàn đã quá giờ kết thúc nhưng chưa xác nhận khách đến')
                            : ($english ? 'Booking passed its scheduled end' : 'Đặt bàn đã quá giờ kết thúc dự kiến'),
                        'message' => $needsArrivalReview
                            ? ($english ? "Booking {$booking->order_id} passed its scheduled end time without both customer and staff arrival confirmation. It was automatically marked as a no-show."
                                : "Đặt bàn {$booking->order_id} đã qua end_time mà chưa đủ xác nhận khách đến từ khách và nhà hàng; hệ thống đã tự chuyển thành Khách bỏ đơn.")
                            : ($english ? "Booking {$booking->order_id} passed its scheduled end time without a recorded table turnover. Please confirm the actual guest departure and cleaning status."
                                : "Đặt bàn {$booking->order_id} đã quá end_time nhưng chưa ghi nhận khách rời/bàn sẵn sàng. Vui lòng xác nhận tình trạng thực tế."),
                    ]
                );
            }
        }

        $lateDeliveries = Delivery::where('delivery_status', 'shipping')->where('D_payment_status', 'paid')
            ->whereNotNull('estimated_completion_at')->where('estimated_completion_at', '<=', now())->get();
        foreach ($lateDeliveries as $delivery) {
            foreach ($staff as $user) {
                $english = $user->preferred_language === 'en';
                UserNotification::firstOrCreate(
                    ['event_key' => "delivery-late:{$user->user_id}:{$delivery->delivery_id}:{$delivery->estimated_completion_at->format('YmdHi')}"],
                    [
                        'user_id' => $user->user_id,
                        'type' => 'delivery_late_reminder',
                        'title' => $english ? 'Delivery estimate has passed' : 'Đơn giao đã quá giờ dự tính',
                        'message' => $english
                            ? "Delivery {$delivery->delivery_id} passed its estimated arrival time. Please contact the courier/customer and record the actual outcome; no delivery status is changed automatically."
                            : "Đơn giao {$delivery->delivery_id} đã quá giờ đến dự tính. Vui lòng liên hệ shipper/khách và ghi nhận kết quả thực tế; hệ thống không tự đổi trạng thái giao.",
                    ]
                );
            }
        }
    }

    private function sendKitchenPreparationReminders(): void
    {
        $staff = User::where('role', 'admin')->get(['user_id', 'role', 'preferred_language']);
        if ($staff->isEmpty()) return;

        $dueBookings = BookingTable::whereIn('booking_status', ['confirmed', 'guest_arrived'])
            ->where('B_payment_status', 'paid')->whereNotNull('preparation_estimated_at')
            ->whereNull('preparation_started_at')->where('preparation_estimated_at', '<=', now())
            ->with('order.items', 'order.bill', 'order.user')->get();
        foreach ($dueBookings as $booking) {
            if (!$booking->order || $booking->order->items->isEmpty()) continue;
            $bookingEnd = $booking->startsAt()->setTimeFromTimeString((string) $booking->end_time);
            if (!$bookingEnd->isFuture()) continue;
            foreach ($staff->filter(fn (User $user) => $user->hasOrderTaskPermission('kitchen')) as $user) {
                UserNotification::firstOrCreate(['event_key' => "kitchen-prep-booking:{$user->user_id}:{$booking->order_id}"], [
                    'user_id' => $user->user_id, 'type' => 'kitchen_prep_reminder',
                    'title' => 'Đến giờ chuẩn bị món đặt trước',
                    'message' => $this->kitchenReminderPayload(
                        'booking', $booking->order, $booking->preparation_estimated_at
                    ),
                ]);
            }
        }

        $dueDeliveries = Delivery::where('delivery_status', 'scheduled')->where('D_payment_status', 'paid')
            ->whereNotNull('preferred_delivery_time')->whereNotNull('preparation_estimated_at')->whereNull('preparation_started_at')
            ->where('preparation_estimated_at', '<=', now())->with('order.items', 'order.bill', 'order.user')->get();
        foreach ($dueDeliveries as $delivery) {
            if (!$delivery->order || $delivery->order->items->isEmpty()) continue;
            foreach ($staff->filter(fn (User $user) => $user->hasOrderTaskPermission('kitchen')) as $user) {
                UserNotification::firstOrCreate(['event_key' => "kitchen-prep-delivery:{$user->user_id}:{$delivery->order_id}"], [
                    'user_id' => $user->user_id, 'type' => 'kitchen_prep_reminder',
                    'title' => 'Đến giờ chuẩn bị đơn ship',
                    'message' => $this->kitchenReminderPayload(
                        'delivery', $delivery->order, $delivery->preparation_estimated_at,
                        $delivery->order->order_type === 'booking_table'
                    ),
                ]);
            }
        }
    }

    private function kitchenReminderPayload(string $kind, $order, $dueAt, bool $transferredBooking = false): string
    {
        return json_encode([
            'kind' => $kind,
            'order_id' => (string) $order->order_id,
            'invoice_code' => (string) ($order->bill?->bill_id ?? $order->order_id),
            'username' => (string) ($order->user?->username ?? ''),
            'due_at' => $dueAt?->toIso8601String(),
            'transferred_booking' => $transferredBooking,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** Notify dispatch-capable staff about paid orders awaiting review and kitchen-ready handoffs. */
    private function sendDispatcherWorkflowReminders(): void
    {
        $dispatchers = User::whereIn('role', ['admin', 'staff'])
            ->get(['user_id', 'role', 'preferred_language'])
            ->filter(fn (User $user) => $user->hasOrderTaskPermission('dispatch'))
            ->values();
        if ($dispatchers->isEmpty()) return;

        $now = now();
        $bookingReviews = BookingTable::where('booking_status', 'awaiting_review')
            ->where('B_payment_status', 'paid')->whereNull('reviewed_at')
            ->with('order.bill')->get()->groupBy('order_id');
        foreach ($bookingReviews as $orderId => $bookings) {
            $booking = $bookings->first();
            $paidAt = $booking->order?->bill?->payment_confirmed_at
                ?? $bookings->sortByDesc('updated_at')->first()?->updated_at;
            $bucket = $this->reviewReminderBucket($paidAt, $now);
            if ($bucket === null) continue;

            $this->notifyDispatchers(
                $dispatchers,
                'booking_review_overdue',
                "booking-review:{$orderId}:{$bucket}",
                'Đặt bàn đã chờ duyệt quá lâu',
                'Booking has been waiting for review',
                "Đặt bàn {$orderId} đã thanh toán nhưng vẫn chờ duyệt. Vui lòng kiểm tra và duyệt hoặc từ chối đơn.",
                "Booking {$orderId} is paid but still awaiting review. Please review and accept or reject it.",
            );
        }

        $deliveryReviews = Delivery::where('delivery_status', 'awaiting_review')
            ->where('D_payment_status', 'paid')->whereNull('reviewed_at')
            ->with('order.bill')->get();
        foreach ($deliveryReviews as $delivery) {
            $paidAt = $delivery->order?->bill?->payment_confirmed_at ?? $delivery->paid_at;
            $bucket = $this->reviewReminderBucket($paidAt, $now);
            if ($bucket === null) continue;

            $this->notifyDispatchers(
                $dispatchers,
                'delivery_review_overdue',
                "delivery-review:{$delivery->delivery_id}:{$bucket}",
                'Đơn ship đã chờ duyệt quá lâu',
                'Delivery has been waiting for review',
                "Đơn ship {$delivery->delivery_id} đã thanh toán nhưng vẫn chờ duyệt. Vui lòng kiểm tra và duyệt hoặc từ chối đơn.",
                "Delivery {$delivery->delivery_id} is paid but still awaiting review. Please review and accept or reject it.",
            );
        }

        $readyDeliveries = Delivery::where('delivery_status', 'ready_for_pickup')
            ->where('D_payment_status', 'paid')->whereNotNull('ready_at')->whereNull('handoff_at')->get();
        foreach ($readyDeliveries as $delivery) {
            $this->notifyDispatchers(
                $dispatchers,
                'delivery_ready_dispatch_reminder',
                "delivery-ready:{$delivery->delivery_id}:{$delivery->ready_at->format('YmdHi')}",
                'Món ship đã sẵn sàng, cần điều phối',
                'Delivery order is ready for dispatch',
                "Đơn ship {$delivery->delivery_id} đã được bếp xác nhận sẵn sàng. Vui lòng phân công shipper và xác nhận bàn giao.",
                "Delivery {$delivery->delivery_id} was marked ready by the kitchen. Please assign a courier and confirm the handoff.",
            );
        }

        $readyBookings = BookingTable::whereIn('booking_status', ['preparing', 'guest_arrived'])
            ->where('B_payment_status', 'paid')->whereNotNull('ready_at')
            ->whereNull('no_show_at')->whereNull('table_ready_at')
            ->with('order')->get()->groupBy('order_id');
        foreach ($readyBookings as $orderId => $bookings) {
            $booking = $bookings->sortBy('ready_at')->first();
            $this->notifyDispatchers(
                $dispatchers,
                'booking_ready_service_reminder',
                "booking-ready:{$orderId}:{$booking->ready_at?->format('YmdHi')}",
                'Món đặt bàn đã sẵn sàng',
                'Preordered booking dishes are ready',
                "Món đặt trước của booking {$orderId} đã sẵn sàng. Vui lòng kiểm tra khách đã tới chưa và điều phối phục vụ phù hợp với thời điểm booking.",
                "Preordered dishes for booking {$orderId} are ready. Please check whether the guest has arrived and coordinate service at the appropriate booking time.",
            );
        }
    }

    /** Start review reminders after five minutes, then repeat once per 15-minute interval. */
    private function reviewReminderBucket($paidAt, $now): ?int
    {
        if (!$paidAt || $paidAt->gt($now->copy()->subMinutes(self::REVIEW_REMINDER_AFTER_MINUTES))) {
            return null;
        }

        $elapsed = (int) floor($paidAt->diffInSeconds($now) / 60);
        return (int) floor(($elapsed - self::REVIEW_REMINDER_AFTER_MINUTES) / self::REVIEW_REMINDER_REPEAT_MINUTES);
    }

    private function notifyDispatchers($dispatchers, string $type, string $eventKey, string $titleVi, string $titleEn, string $messageVi, string $messageEn): void
    {
        foreach ($dispatchers as $user) {
            $english = $user->preferred_language === 'en';
            UserNotification::firstOrCreate(
                ['event_key' => "{$type}:{$user->user_id}:{$eventKey}"],
                [
                    'user_id' => $user->user_id,
                    'type' => $type,
                    'title' => $english ? $titleEn : $titleVi,
                    'message' => $english ? $messageEn : $messageVi,
                ]
            );
        }
    }

    private function sendBookingReminders(UserNotificationService $notifications): void
    {
        $now = now();
        $dueFrom = $now->copy()->subMinute();
        $dueUntil = $now->copy()->addMinute();

        $bookings = BookingTable::whereDate('booking_date', today())
            ->where('booking_status', 'confirmed')
            ->where('B_payment_status', 'paid')
            ->with('order.bill', 'order.user')
            ->get();

        $groups = [];
        foreach ($bookings as $booking) {
            $startsAt = $booking->startsAt();
            $reminderAt = $startsAt->copy()->subMinutes(BookingTable::VISIT_REMINDER_MINUTES);

            if (!$reminderAt->betweenIncluded($dueFrom, $dueUntil)) {
                continue;
            }

            $billId = $booking->order?->bill?->bill_id;
            $key = ($billId ?: $booking->booking_id) . ':' . $startsAt->format('YmdHi');
            $groups[$key][] = $booking;
        }

        foreach ($groups as $group) {
            $first = $group[0];
            $bill = $first->order?->bill;
            $user = $first->order?->user;

            if (!$user) {
                continue;
            }

            $startsAt = $first->startsAt();
            $startTime = $startsAt->format('H:i');
            $endTime = substr((string) $first->end_time, 0, 5);
            $message = "Đơn đặt bàn của bạn vào lúc {$startTime}"
                . ($endTime !== '' ? " đến {$endTime}" : '')
                . ' sẽ bắt đầu sau khoảng 60 phút nữa.';
            $language = PreferredLanguage::forUser($user);
            $mailMessage = $language === 'en'
                ? "Your booking at {$startTime}" . ($endTime !== '' ? "–{$endTime}" : '')
                    . ' is scheduled to begin in about 60 minutes.'
                : $message;
            $eventId = $bill?->bill_id ?: $first->booking_id;
            $eventKey = "booking-reminder:{$user->user_id}:{$eventId}:{$startsAt->format('YmdHi')}";

            $notifications->record(
                $user,
                'booking_reminder',
                'Đơn đặt bàn sắp tới',
                $message,
                $eventKey
            );

            if (!$bill || !$user->email || !$notifications->isEnabled($user, 'booking_reminder', 'email')) {
                continue;
            }

            try {
                Mail::to($user->email)->send(new OrderNotificationMail($bill, $mailMessage, $language));
            } catch (\Throwable $e) {
                Log::error("Gửi mail nhắc booking thất bại cho bill {$bill->bill_id}: " . $e->getMessage());
            }
        }
    }

    private function sendUnlockNotifications(UserNotificationService $notifications): void
    {
        User::whereNotNull('locked_until')
            ->where('locked_until', '<=', now())
            ->get()
            ->each(function (User $user) use ($notifications): void {
                $expiredAt = $user->locked_until;
                $user->locked_until = null;
                $user->save();

                $notifications->record(
                    $user,
                    'account_unlocked',
                    'Tài khoản đã được mở khóa',
                    'Tài khoản của bạn đã được mở khóa sau khi hết thời hạn khóa.',
                    "account-unlocked:{$user->user_id}:{$expiredAt?->timestamp}"
                );

                if (!$user->email || !$notifications->isEnabled($user, 'account_unlocked', 'email')) {
                    return;
                }

                try {
                    Mail::to($user->email)->send(new UserUnlockedMail($user, false));
                } catch (\Throwable $e) {
                    Log::error('Gửi mail hết hạn khóa thất bại', [
                        'user_id' => $user->user_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });
    }
}
