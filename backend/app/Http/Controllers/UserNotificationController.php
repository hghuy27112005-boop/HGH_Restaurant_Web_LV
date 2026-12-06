<?php

namespace App\Http\Controllers;

use App\Models\UserNotification;
use App\Models\UserNotificationPreference;
use App\Services\UserNotificationService;
use App\Support\PreferredLanguage;
use Illuminate\Http\Request;

class UserNotificationController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'type' => ['nullable', 'in:kitchen_prep_reminder'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'cursor' => ['sometimes', 'string', 'max:512'],
        ]);
        $user = $request->user();
        $language = PreferredLanguage::fromRequest($request);
        $query = UserNotification::where('user_id', $user->user_id)
            ->where('type', '!=', 'password_reset_otp');
        if (($validated['type'] ?? null) !== null) {
            $query->where('type', $validated['type']);
        }
        $unreadQuery = clone $query;

        $limit = (int) ($validated['limit'] ?? 30);
        if (!empty($validated['cursor'])) {
            $cursor = json_decode(base64_decode($validated['cursor'], true) ?: '', true);
            if (!is_array($cursor) || !is_numeric($cursor['id'] ?? null) || !is_string($cursor['created_at'] ?? null)) {
                return response()->json(['message' => 'Invalid notification cursor.'], 422);
            }
            try {
                \Illuminate\Support\Carbon::parse($cursor['created_at']);
            } catch (\Throwable) {
                return response()->json(['message' => 'Invalid notification cursor.'], 422);
            }
            $query->where(function ($builder) use ($cursor) {
                $builder->where('created_at', '<', $cursor['created_at'])
                    ->orWhere(function ($tie) use ($cursor) {
                        $tie->where('created_at', '=', $cursor['created_at'])
                            ->where('id', '<', (int) $cursor['id']);
                    });
            });
        }

        $rows = (clone $query)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();
        $hasMore = $rows->count() > $limit;
        if ($hasMore) $rows->pop();
        $last = $rows->last();
        $nextCursor = $hasMore && $last
            ? base64_encode(json_encode([
                'created_at' => $last->getRawOriginal('created_at'),
                'id' => $last->id,
            ], JSON_THROW_ON_ERROR))
            : null;

        $notifications = $rows
            ->map(fn (UserNotification $notification) => [
                'id' => $notification->id,
                'type' => $notification->type,
                'event_key' => $notification->event_key,
                'title' => $this->localizedTitle($notification, $language),
                'message' => $this->localizedMessage($notification, $language),
                'is_read' => $notification->read_at !== null,
                'created_at' => $notification->created_at,
            ]);

        return response()->json([
            'data' => $notifications,
            'has_more' => $hasMore,
            'next_cursor' => $nextCursor,
            'unread_count' => $unreadQuery
                ->whereNull('read_at')
                ->count(),
        ]);
    }

    private function localizedTitle(UserNotification $notification, string $language): string
    {
        if ($language !== 'en') {
            if ($notification->type === 'refund_update') return 'Đã ghi nhận hoàn tiền VNPay';
            return $notification->title;
        }

        return match ($notification->type) {
            'booking_reminder' => str_contains($notification->message, 'đang trong quá trình nấu')
                ? 'Booking preparation started' : 'Upcoming booking',
            'delivery_preparing' => 'Delivery order is being prepared',
            'delivery_in_transit' => 'Your delivery is on its way',
            'kitchen_prep_reminder' => 'Kitchen preparation reminder',
            'monthly_dish_winner' => 'Monthly dish voting has ended',
            'monthly_dish_no_winner' => 'Monthly dish voting: no winner',
            'account_locked' => 'Account locked',
            'account_unlocked' => 'Account access restored',
            'delivery_receipt_otp' => 'Delivery handoff verification',
            'refund_update' => 'VNPay refund recorded',
            'delivery_review_ready' => 'Delivery order awaits review',
            'delivery_schedule_updated' => 'Delivery estimate updated',
            'delivery_resolution_updated' => 'Delivery issue resolved',
            default => $notification->title,
        };
    }

    private function localizedMessage(UserNotification $notification, string $language): string
    {
        if ($notification->type === 'kitchen_prep_reminder') {
            return $this->kitchenPreparationReminderMessage($notification, $language === 'en');
        }

        if ($notification->type === 'monthly_dish_winner'
            && preg_match('/^monthly-dish-winner:(\d{4})-(\d{2}):\d+$/', (string) $notification->event_key, $matches)) {
            $period = "{$matches[2]}/{$matches[1]}";

            return $language === 'en'
                ? "The new-dish vote for {$period} has ended. Please contact the chatbot for more details."
                : "Đã kết thúc bình chọn món mới kỳ {$period}. Vui lòng liên hệ chatbot để biết thêm thông tin chi tiết.";
        }

        if ($language !== 'en') {
            if ($notification->type === 'refund_update') return $this->refundUpdateMessage($notification, false);
            if ($notification->type === 'delivery_schedule_updated') return $this->deliveryScheduleMessage($notification, false);
            if ($notification->type === 'delivery_resolution_updated') return $this->deliveryResolutionMessage($notification, false);
            return $notification->message;
        }

        if ($notification->type === 'refund_update') return $this->refundUpdateMessage($notification, true);

        return match ($notification->type) {
            'booking_reminder' => $this->bookingReminderMessage($notification->message),
            'delivery_preparing' => $this->deliveryPreparingMessage($notification->message),
            'delivery_in_transit' => $notification->message,
            'monthly_dish_winner', 'monthly_dish_no_winner' => $notification->message,
            'account_locked' => $this->accountLockedMessage($notification->message),
            'account_unlocked' => str_contains($notification->message, 'hết thời hạn')
                ? 'Your account has been unlocked because the suspension period has ended.'
                : 'Your account has been unlocked.',
            'delivery_receipt_otp' => preg_replace('/Mã nhận hàng của bạn là/', 'Your delivery code is', str_replace('Chỉ đọc mã cho shipper sau khi đã nhận món và thanh toán phí giao hàng. Mã hết hạn sau 5 phút.', 'Give it to the courier only after receiving your order and paying the delivery fee. It expires in 5 minutes.', $notification->message)),
            'delivery_schedule_updated' => $this->deliveryScheduleMessage($notification, true),
            'delivery_resolution_updated' => $this->deliveryResolutionMessage($notification, true),
            default => $notification->message,
        };
    }

    private function kitchenPreparationReminderMessage(UserNotification $notification, bool $english): string
    {
        $payload = json_decode($notification->message, true);
        if (!is_array($payload)) return $notification->message;

        $kind = (string) ($payload['kind'] ?? '');
        $invoice = (string) ($payload['invoice_code'] ?? $payload['order_id'] ?? '');
        $username = trim((string) ($payload['username'] ?? ''));
        $customer = $username !== ''
            ? ($english ? "customer {$username}" : "khách {$username}")
            : ($english ? 'customer' : 'khách hàng');
        $dueAt = null;
        if (!empty($payload['due_at'])) {
            try {
                $dueAt = \Illuminate\Support\Carbon::parse($payload['due_at'])
                    ->format($english ? 'M j, Y H:i' : 'H:i d/m/Y');
            } catch (\Throwable) {
                $dueAt = null;
            }
        }

        if ($kind === 'booking') {
            return $english
                ? "Booking invoice {$invoice} for {$customer} has reached its estimated kitchen time" . ($dueAt ? " ({$dueAt})" : '') . '. Please confirm when preparation actually starts.'
                : "Đặt bàn hóa đơn {$invoice} của {$customer} đã tới mốc chuẩn bị dự kiến" . ($dueAt ? " ({$dueAt})" : '') . '. Vui lòng xác nhận khi bếp thực sự bắt đầu chuẩn bị.';
        }

        $transferred = (bool) ($payload['transferred_booking'] ?? false);
        if ($english) {
            $label = $transferred ? 'Scheduled delivery transferred from a booking' : 'Scheduled delivery';
            return "{$label} invoice {$invoice} for {$customer} has reached its estimated kitchen time" . ($dueAt ? " ({$dueAt})" : '') . '. Please review and confirm when cooking actually starts.';
        }

        $label = $transferred ? 'Đơn ship chuyển từ đặt bàn' : 'Đơn ship có hẹn';
        return "{$label} hóa đơn {$invoice} của {$customer} đã tới mốc nấu dự kiến" . ($dueAt ? " ({$dueAt})" : '') . '. Vui lòng kiểm tra và xác nhận khi bếp thực sự bắt đầu nấu.';
    }

    private function deliveryScheduleMessage(UserNotification $notification, bool $english): string
    {
        $payload = json_decode($notification->message, true);
        if (!is_array($payload)) return $english ? 'The restaurant updated your delivery estimate. Times are estimates only.' : 'Nhà hàng đã cập nhật giờ giao dự tính. Đây chỉ là mốc ước tính.';
        $prep = !empty($payload['preparation_estimated_at'])
            ? \Illuminate\Support\Carbon::parse($payload['preparation_estimated_at'])->format($english ? 'M j, Y H:i' : 'H:i d/m/Y')
            : null;
        $eta = !empty($payload['estimated_completion_at'])
            ? \Illuminate\Support\Carbon::parse($payload['estimated_completion_at'])->format($english ? 'M j, Y H:i' : 'H:i d/m/Y')
            : null;
        if ($english) return 'The restaurant updated your delivery estimate.' . ($prep ? " Estimated preparation: {$prep}." : '') . ($eta ? " Estimated arrival: {$eta}." : '') . ' Times are estimates only, not guarantees.';
        return 'Nhà hàng đã cập nhật giờ giao dự tính.' . ($prep ? " Giờ chuẩn bị dự tính: {$prep}." : '') . ($eta ? " Giờ nhận dự tính: {$eta}." : '') . ' Các mốc này chỉ là ước tính, không phải cam kết.';
    }

    private function deliveryResolutionMessage(UserNotification $notification, bool $english): string
    {
        $payload = json_decode($notification->message, true) ?: [];
        $status = (string) ($payload['payment_status'] ?? 'refund_pending');
        $food = $status === 'refunded'
            ? ($english ? 'The restaurant recorded the VNPay refund; confirm receipt in your refund requests.' : 'Nhà hàng đã ghi nhận hoàn VNPay; hãy xác nhận đã nhận trong mục yêu cầu hoàn tiền.')
            : ($english ? 'The VNPay refund is pending restaurant processing.' : 'Yêu cầu hoàn VNPay đang chờ nhà hàng xử lý.');
        return ($english ? 'The delivery will not be carried over to another day. ' : 'Đơn giao không được tự chuyển sang ngày khác. ') . $food . ($english ? ' Courier delivery fees are settled directly with the courier and are not part of the restaurant refund.' : ' Phí ship giao dịch trực tiếp với shipper, không thuộc khoản nhà hàng hoàn.');
    }

    private function refundUpdateMessage(UserNotification $notification, bool $english): string
    {
        $payload = json_decode($notification->message, true) ?: [];
        $billId = (string) ($payload['bill_id'] ?? '');
        $amount = number_format((float) ($payload['amount'] ?? 0), 0, '.', ',');
        return $english
            ? "VNPay confirmed a refund request for invoice {$billId} ({$amount} VND). Confirm receipt after the money reaches your account."
            : "VNPay đã xác nhận yêu cầu hoàn cho hóa đơn {$billId} ({$amount}đ). Hãy xác nhận đã nhận tiền sau khi tiền về tài khoản.";
    }

    private function bookingReminderMessage(string $message): string
    {
        if (str_contains($message, 'đang trong quá trình nấu')) {
            preg_match('/mã hóa đơn ([^,.]+)/', $message, $invoice);
            $invoiceText = isset($invoice[1]) ? " (invoice {$invoice[1]})" : '';
            return "Your booking{$invoiceText} is being prepared. Please plan your visit to the restaurant.";
        }

        preg_match('/lúc (\d{2}:\d{2})(?: đến (\d{2}:\d{2}))?/', $message, $times);
        $timeRange = $times[1] ?? null;

        if (isset($times[2])) {
            $timeRange .= '–' . $times[2];
        }

        return $timeRange
            ? "Your booking at {$timeRange} is scheduled to begin in about 60 minutes."
            : 'Your booking is scheduled to begin in about 60 minutes.';
    }

    private function deliveryPreparingMessage(string $message): string
    {
        preg_match('/mã hóa đơn ([^,.]+)/', $message, $invoice);
        preg_match('/lúc (\d{2}:\d{2}(?: \d{2}\/\d{2}\/\d{4})?)/', $message, $arrival);
        $invoiceText = isset($invoice[1]) ? " (invoice {$invoice[1]})" : '';
        $arrivalText = isset($arrival[1]) ? " Expected arrival: {$arrival[1]}." : '';

        return "Your delivery order{$invoiceText} is being prepared. Dispatch and arrival times are estimates and may change with actual kitchen progress.{$arrivalText}";
    }

    private function accountLockedMessage(string $message): string
    {
        preg_match('/đến ([^.]+)/', $message, $until);

        return isset($until[1])
            ? "Your account is locked until {$until[1]}."
            : 'Your account is locked.';
    }

    public function markRead(Request $request, int $notificationId)
    {
        $notification = UserNotification::where('user_id', $request->user()->user_id)
            ->whereKey($notificationId)
            ->firstOrFail();

        if ($notification->read_at === null) {
            $notification->update(['read_at' => now()]);
        }

        return response()->json(['success' => true]);
    }

    public function markAllRead(Request $request)
    {
        UserNotification::where('user_id', $request->user()->user_id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['success' => true]);
    }

    public function preferences(Request $request, UserNotificationService $service)
    {
        return response()->json([
            'data' => $service->getPreferences($request->user()),
        ]);
    }

    public function updatePreferences(Request $request, UserNotificationService $service)
    {
        $allowedTypes = implode(',', UserNotificationService::TYPES);
        $validated = $request->validate([
            'preferences' => ['required', 'array:' . $allowedTypes],
            'preferences.*' => ['required', 'array:email'],
            'preferences.*.email' => ['required', 'boolean'],
        ]);

        foreach (UserNotificationService::TYPES as $type) {
            if (!array_key_exists($type, $validated['preferences'])) {
                continue;
            }

            $preference = $validated['preferences'][$type];
            UserNotificationPreference::updateOrCreate(
                [
                    'user_id' => $request->user()->user_id,
                    'type' => $type,
                ],
                [
                    'in_app_enabled' => true,
                    'email_enabled' => $preference['email'],
                ]
            );
        }

        return response()->json([
            'success' => true,
            'data' => $service->getPreferences($request->user()),
        ]);
    }
}
