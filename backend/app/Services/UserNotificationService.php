<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserNotificationPreference;
use Illuminate\Support\Facades\Mail;

class UserNotificationService
{
    public const TYPES = [
        'booking_reminder',
        'delivery_preparing',
        'delivery_in_transit',
        'delivery_arrived',
        'account_locked',
        'account_unlocked',
        'refund_update',
    ];

    public function getPreferences(User $user): array
    {
        $preferences = UserNotificationPreference::where('user_id', $user->user_id)
            ->get()
            ->keyBy('type');

        $result = [];
        foreach (self::TYPES as $type) {
            $preference = $preferences->get($type);
            $result[$type] = [
                'in_app' => true,
                'email' => $preference?->email_enabled ?? false,
            ];
        }

        return $result;
    }

    public function isEnabled(User $user, string $type, string $channel): bool
    {
        if (!in_array($type, self::TYPES, true) || !in_array($channel, ['in_app', 'email'], true)) {
            return false;
        }

        if ($channel === 'in_app') {
            return true;
        }

        $column = $channel . '_enabled';
        $enabled = UserNotificationPreference::where('user_id', $user->user_id)
            ->where('type', $type)
            ->value($column);

        return $enabled === null ? false : (bool) $enabled;
    }

    public function record(
        User $user,
        string $type,
        string $title,
        string $message,
        string $eventKey
    ): void {
        UserNotification::firstOrCreate(
            ['event_key' => $eventKey],
            [
                'user_id' => $user->user_id,
                'type' => $type,
                'title' => $title,
                'message' => $message,
            ]
        );
    }

    public function sendRefundRecorded(User $user, \App\Models\Bill $bill, \App\Models\RefundRequest $refund): void
    {
        $english = $user->preferred_language === 'en';
        UserNotification::firstOrCreate(
            ['event_key' => 'vnpay-refund-recorded:' . $refund->refund_request_id],
            [
                'user_id' => $user->user_id,
                'type' => 'refund_update',
                'title' => $english ? 'VNPay refund recorded' : 'Đã ghi nhận hoàn tiền VNPay',
                'message' => json_encode([
                    'kind' => 'refund_recorded',
                    'bill_id' => (string) $bill->bill_id,
                    'amount' => (float) $refund->amount,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]
        );
    }

    public function sendDeliveryPreparationStarted(User $user, $delivery, int $eventId): void
    {
        $english = $user->preferred_language === 'en';
        $billId = $delivery->order?->bill?->bill_id;
        $dispatch = $delivery->ship_at?->format('H:i d/m/Y');
        $arrival = $delivery->estimated_completion_at?->format('H:i d/m/Y');
        $message = $english
            ? 'Your delivery order' . ($billId ? " {$billId}" : '') . ' is being prepared.'
                . ($dispatch ? " Estimated dispatch: {$dispatch}." : '')
                . ($arrival ? " Estimated arrival: {$arrival}." : '')
                . ' These times are estimates.'
            : 'Đơn đặt ship' . ($billId ? " {$billId}" : '') . ' của bạn đang được chuẩn bị.'
                . ($dispatch ? " Bắt đầu giao dự kiến: {$dispatch}." : '')
                . ($arrival ? " Tới nơi dự kiến: {$arrival}." : '')
                . ' Đây là các mốc ước tính.';

        $this->record($user, 'delivery_preparing', $english ? 'Delivery order is being prepared' : 'Đơn ship đang được chuẩn bị', $message, "delivery-preparing-started:{$eventId}");
        if ($user->email && $billId && $this->isEnabled($user, 'delivery_preparing', 'email')) {
            try {
                Mail::to($user->email)->send(new \App\Mail\OrderNotificationMail($delivery->order->bill, $message, $english ? 'en' : 'vi'));
            } catch (\Throwable $exception) {
                report(new \RuntimeException('Delivery preparation email could not be sent.'));
            }
        }
    }

    public function sendDeliveryInTransit(User $user, $delivery, int $eventId): void
    {
        $english = $user->preferred_language === 'en';
        $bill = $delivery->order?->bill;
        $code = $bill?->bill_id ?? $delivery->order_id;
        $message = $english
            ? "Your delivery order {$code} is fully prepared and on its way. Please arrange to receive it."
            : "Đơn đặt ship {$code} của bạn đã hoàn tất chuẩn bị và đang trên đường giao hàng, vui lòng sắp xếp thời gian nhận hàng.";
        $this->record($user, 'delivery_in_transit', $english ? 'Your delivery is on its way' : 'Đơn ship đang trên đường giao', $message, "delivery-in-transit:{$eventId}");
        if ($user->email && $bill && $this->isEnabled($user, 'delivery_in_transit', 'email')) {
            try {
                Mail::to($user->email)->send(new \App\Mail\OrderNotificationMail($bill, $message, $english ? 'en' : 'vi'));
            } catch (\Throwable $exception) {
                report(new \RuntimeException('Delivery in-transit email could not be sent.'));
            }
        }
    }

    public function sendDeliveryArrived(User $user, $delivery, int $eventId): void
    {
        $english = $user->preferred_language === 'en';
        $bill = $delivery->order?->bill;
        $code = (string) ($bill?->bill_id ?? '');
        if ($code === '') {
            report(new \RuntimeException('Delivery arrival notification skipped because the invoice bill_id is missing.'));
            return;
        }

        $message = $english
            ? "Your delivery order {$code} has arrived. Please receive it."
            : "Đơn giao hàng {$code} của bạn đã đến, vui lòng nhận hàng.";
        $payload = json_encode(['bill_id' => $code], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->record(
            $user,
            'delivery_arrived',
            $english ? 'Your delivery has arrived' : 'Đơn giao hàng đã đến',
            $payload,
            "delivery-arrived:{$eventId}"
        );

        if ($user->email && $bill && $this->isEnabled($user, 'delivery_arrived', 'email')) {
            try {
                Mail::to($user->email)->send(new \App\Mail\OrderNotificationMail($bill, $message, $english ? 'en' : 'vi'));
            } catch (\Throwable $exception) {
                report(new \RuntimeException('Delivery arrival email could not be sent.'));
            }
        }
    }

    /** Required customer notice when dispatch changes an estimated schedule. */
    public function sendDeliveryScheduleUpdate(User $user, $delivery, int $eventId): void
    {
        $prep = $delivery->preparation_estimated_at?->toIso8601String();
        $eta = $delivery->estimated_completion_at?->toIso8601String();
        $payload = json_encode([
            'preparation_estimated_at' => $prep,
            'estimated_completion_at' => $eta,
            'delivery_started_at' => $delivery->delivery_started_at?->toIso8601String(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $english = $user->preferred_language === 'en';
        UserNotification::firstOrCreate(
            ['event_key' => 'delivery-schedule-updated:' . $eventId],
            [
                'user_id' => $user->user_id,
                'type' => 'delivery_schedule_updated',
                'title' => $english ? 'Delivery estimate updated' : 'Đã cập nhật giờ giao dự tính',
                'message' => $payload,
            ]
        );
    }

    public function sendDeliveryResolutionUpdate(User $user, int $eventId, string $refundMethod, string $paymentStatus): void
    {
        UserNotification::firstOrCreate(
            ['event_key' => 'delivery-resolution:' . $eventId],
            [
                'user_id' => $user->user_id,
                'type' => 'delivery_resolution_updated',
                'title' => $user->preferred_language === 'en' ? 'Delivery issue resolved' : 'Đã xử lý đơn giao thất bại',
                'message' => json_encode([
                    'refund_method' => $refundMethod,
                    'payment_status' => $paymentStatus,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]
        );
    }
}
