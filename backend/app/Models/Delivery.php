<?php

namespace App\Models;

use App\Mail\OrderNotificationMail;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Services\UserNotificationService;
use App\Support\PreferredLanguage;

class Delivery extends Model
{
    protected $table = 'deliveries';

    protected $primaryKey = 'delivery_id';
    public $incrementing = false;
    protected $keyType = 'string';

    public $timestamps = true;

    protected $fillable = [
        'delivery_id',
        'order_id',
        'address',
        'distance_km',
        'estimated_duration_minutes',
        'preferred_delivery_time',
        'shipping_fee',
        'destination_lat',
        'destination_lng',
        'D_payment_status',
        'delivery_status',
        'paid_at',
        'delivery_started_at',
        'estimated_completion_at',
        'delivered_at',
        'cooking_at',
        'ship_at',
        'preparation_estimated_at', 'preparation_started_at', 'prep_confirmed_at', 'ready_at', 'handoff_at', 'rejection_reason',
        'courier_user_id', 'courier_assigned_at', 'courier_arrived_at', 'courier_fee_collected_at', 'courier_fee_collected_by', 'courier_dispatch_published_at',
    ];

    protected $casts = [
        'distance_km' => 'float',
        'estimated_duration_minutes' => 'integer',
        'preferred_delivery_time' => 'string',
        'shipping_fee' => 'integer',
        'destination_lat' => 'float',
        'destination_lng' => 'float',
        'paid_at' => 'datetime',
        'delivery_started_at' => 'datetime',
        'estimated_completion_at' => 'datetime',
        'delivered_at' => 'datetime',
        'cooking_at' => 'datetime',
        'ship_at' => 'datetime',
        'preparation_estimated_at' => 'datetime', 'preparation_started_at' => 'datetime',
        'ready_at' => 'datetime', 'prep_confirmed_at' => 'datetime', 'handoff_at' => 'datetime', 'reviewed_at' => 'datetime',
        'created_at' => 'datetime',
        'courier_assigned_at' => 'datetime', 'courier_dispatch_published_at' => 'datetime',
        'courier_arrived_at' => 'datetime',
        'courier_fee_collected_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    // ============================================
    // RELATIONSHIPS
    // ============================================

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id', 'order_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function courier()
    {
        return $this->belongsTo(User::class, 'courier_user_id', 'user_id');
    }

    // Get user through order relationship
    public function getCustomerInfo()
    {
        return $this->order?->user;
    }

    // ============================================
    // LỊCH NẤU / GIAO (tính 1 lần lúc thanh toán)
    // ============================================

    public const PREP_MINUTES = 20;

    public static function preparationMinutesForOrder(?Order $order): int
    {
        $portions = (int) ($order?->items()->sum('quantity') ?? 0);
        return self::preparationMinutesForPortions($portions);
    }

    public static function preparationMinutesForPortions(int $portions): int
    {
        return self::PREP_MINUTES + (10 * max(0, $portions));
    }

    public const PREPARATION_OPEN_HOUR = 7;
    public const RESTAURANT_CLOSE_HOUR = 22;
    /** Retained for old callers; online payment wait is not part of the estimate. */
    public const PAYMENT_WAIT_MINUTES = 0;

    /** Earliest valid kitchen start on an operating day, in the configured restaurant timezone. */
    public static function earliestPreparationStartAt(Carbon $now): Carbon
    {
        $start = $now->copy();
        $opening = $start->copy()->setTime(self::PREPARATION_OPEN_HOUR, 0, 0);
        $closing = $start->copy()->setTime(self::RESTAURANT_CLOSE_HOUR, 0, 0);

        if ($start->lt($opening)) return $opening;
        if ($start->gte($closing)) return $opening->addDay();

        return $start;
    }

    public static function earliestBookingArrivalAt(Carbon $now, int $preparationMinutes): Carbon
    {
        $prepStart = self::earliestPreparationStartAt($now);
        $arrival = $prepStart->copy()->addMinutes(max(0, $preparationMinutes));
        $closing = $prepStart->copy()->setTime(self::RESTAURANT_CLOSE_HOUR, 0, 0);

        if ($arrival->gt($closing)) {
            $prepStart = $prepStart->copy()->addDay()->setTime(self::PREPARATION_OPEN_HOUR, 0, 0);
            $arrival = $prepStart->copy()->addMinutes(max(0, $preparationMinutes));
        }

        return self::ceilToMinute($arrival);
    }

    /** Earliest booking arrival for its selected date, keeping the estimate on that date. */
    public static function earliestBookingArrivalForDateAt(Carbon $now, string $bookingDate, int $preparationMinutes): Carbon
    {
        $date = Carbon::parse($bookingDate, $now->getTimezone())->startOfDay();
        $prepStart = $date->copy()->setTime(self::PREPARATION_OPEN_HOUR, 0, 0);
        if ($date->isSameDay($now) && $now->greaterThan($prepStart)) {
            $prepStart = $now->copy();
        }

        return self::ceilToMinute($prepStart->addMinutes(max(0, $preparationMinutes)));
    }

    private static function ceilToMinute(Carbon $value): Carbon
    {
        $floor = $value->copy()->startOfMinute();
        return $floor->lt($value) ? $floor->addMinute() : $floor;
    }

    /** Earliest receipt ETA = earliest kitchen start + preparation + route duration. */
    public static function earliestArrivalAt(Carbon $now, int $durationMinutes, ?int $preparationMinutes = null): Carbon
    {
        $preparationMinutes = $preparationMinutes ?? self::PREP_MINUTES;
        $start = self::earliestPreparationStartAt($now);
        $arrival = $start->copy()->addMinutes(max(0, $preparationMinutes) + max(0, $durationMinutes));
        $closing = $start->copy()->setTime(self::RESTAURANT_CLOSE_HOUR, 0, 0);
        if ($arrival->gt($closing)) {
            $start = $start->copy()->addDay()->setTime(self::PREPARATION_OPEN_HOUR, 0, 0);
            $arrival = $start->copy()->addMinutes(max(0, $preparationMinutes) + max(0, $durationMinutes));
        }

        return self::ceilToMinute($arrival);
    }

    /**
     * Giờ hẹn (trong hôm nay, <= 22:00) mà sớm hơn "giờ tới sớm nhất" thì không hợp lệ.
     * Hẹn sau 22:00 vẫn được; lịch dự kiến chuyển sang mốc chuẩn bị sớm nhất ngày hoạt động kế tiếp.
     */
    public static function isPreferredArrivalTooEarly(?string $preferredTime, int $durationMinutes, Carbon $now, ?int $preparationMinutes = null): bool
    {
        if (!$preferredTime) {
            return false;
        }

        $preferredAt = $now->copy()->setTimeFromTimeString($preferredTime);
        if ($preferredAt->lte($now)) $preferredAt->addDay();
        if ($preferredAt->gt($preferredAt->copy()->setTime(self::RESTAURANT_CLOSE_HOUR, 0, 0))) {
            return false;
        }

        return $preferredAt->lt(self::earliestArrivalForEdit($now, $durationMinutes, $preparationMinutes, $preferredTime));
    }

    /**
     * Lịch dự kiến cho 1 đơn chưa tạo (không lưu DB) — dùng cho API preview.
     */
    public static function previewSchedule(int $durationMinutes, ?string $preferredTime, ?Carbon $now = null, ?int $preparationMinutes = null): array
    {
        $now = ($now ?? now())->copy();

        $draft = new self([
            'estimated_duration_minutes' => $durationMinutes,
            'preferred_delivery_time' => $preferredTime,
        ]);
        $draft->estimated_duration_minutes = $durationMinutes;
        $draft->preferred_delivery_time = $preferredTime;
        $draft->applyCookingSchedule($now, $preparationMinutes);

        return [
            'cooking_at' => $draft->cooking_at?->toIso8601String(),
            'ship_at' => $draft->ship_at?->toIso8601String(),
            'estimated_completion_at' => $draft->estimated_completion_at?->toIso8601String(),
            'earliest_arrival_at' => self::earliestArrivalAt($now, $durationMinutes, $preparationMinutes)->toIso8601String(),
            'preferred_time_too_early' => self::isPreferredArrivalTooEarly($preferredTime, $durationMinutes, $now, $preparationMinutes),
            'estimated_notice' => 'Estimated times only; actual preparation and delivery progress require staff confirmation.',
        ];
    }

    public function getEstimatedPreparationAtAttribute(): ?Carbon
    {
        return $this->attributes['preparation_estimated_at'] ?? $this->attributes['cooking_at'] ?? null
            ? Carbon::parse($this->attributes['preparation_estimated_at'] ?? $this->attributes['cooking_at'])
            : null;
    }

    /** Kitchen start corresponding to a requested delivery time, clamped to the next valid prep window. */
    public function preferredCookingAt(Carbon $reference): ?Carbon
    {
        if (!$this->preferred_delivery_time) {
            return null;
        }

        $prepMinutes = self::preparationMinutesForOrder($this->order);
        $duration = (int) ($this->estimated_duration_minutes ?? 30);
        $earliest = self::earliestPreparationStartAt($reference);
        $preferredAt = $reference->copy()->setTimeFromTimeString((string) $this->preferred_delivery_time);
        if ($preferredAt->lte($reference)) $preferredAt->addDay();
        if ($preferredAt->gt($reference->copy()->setTime(self::RESTAURANT_CLOSE_HOUR, 0, 0))) {
            $cookAt = $reference->copy()->addDay()->setTime(self::PREPARATION_OPEN_HOUR, 0, 0);
        } else {
            $cookAt = $preferredAt->copy()->subMinutes($prepMinutes + $duration);
            if ($cookAt->lt($earliest)) $cookAt = $earliest;
        }

        $estimatedArrival = $cookAt->copy()->addMinutes($prepMinutes + $duration);
        $closing = $cookAt->copy()->setTime(self::RESTAURANT_CLOSE_HOUR, 0, 0);
        if ($estimatedArrival->gt($closing)) {
            $cookAt = $cookAt->copy()->addDay()->setTime(self::PREPARATION_OPEN_HOUR, 0, 0);
        }

        return $cookAt;
    }

    /** Check whether a preferred receipt time is earlier than the current estimated schedule allows. */
    public function isPreferredTimeTooClose(Carbon $now): bool
    {
        $duration = (int) ($this->estimated_duration_minutes ?? 30);
        return self::isPreferredArrivalTooEarly(
            $this->preferred_delivery_time,
            $duration,
            $now,
            self::preparationMinutesForOrder($this->order)
        );
    }

    // ============================================
    // CHỈNH SỬA ĐƠN ĐÃ THANH TOÁN (địa chỉ + giờ hẹn nhận hàng)
    // ============================================

    /** Retained for legacy callers; no extra fixed edit lead time is added to the schedule. */
    public const EDIT_MIN_LEAD_MINUTES = 0;

    /**
     * Đơn đã thanh toán còn sửa được trước lúc bếp thực sự bắt đầu chuẩn bị.
     */
    public function canBeModified(?Carbon $now = null): bool
    {
        $now = $now ?? now();

        return in_array($this->delivery_status, ['waiting_approval', 'scheduled'], true)
            && $this->D_payment_status === 'paid'
            && $this->preparation_started_at === null;
    }

    /** Same earliest-arrival rule for editing an already-paid order. */
    public static function earliestArrivalForEdit(
        Carbon $now,
        int $durationMinutes,
        ?int $preparationMinutes = null,
        ?string $preferredTime = null
    ): Carbon
    {
        if (!$preferredTime) {
            return self::earliestArrivalAt($now, $durationMinutes, $preparationMinutes);
        }

        $preferredAt = self::preferredArrivalForEdit($preferredTime, $now);
        $afterClosing = $preferredAt->gt($preferredAt->copy()->setTime(self::RESTAURANT_CLOSE_HOUR, 0, 0));
        $start = $preferredAt->copy()->startOfDay()->setTime(self::PREPARATION_OPEN_HOUR, 0, 0);
        if ($afterClosing) {
            $start->addDay();
        } elseif ($preferredAt->isSameDay($now)) {
            $start = self::earliestPreparationStartAt($now);
        }

        return self::arrivalForPreparationStart($start, $durationMinutes, $preparationMinutes);
    }

    private static function preferredArrivalForEdit(string $preferredTime, Carbon $now): Carbon
    {
        $preferredAt = $now->copy()->setTimeFromTimeString($preferredTime);
        if ($preferredAt->lte($now)) {
            $preferredAt->addDay();
        }

        return $preferredAt;
    }

    private static function arrivalForPreparationStart(Carbon $start, int $durationMinutes, ?int $preparationMinutes): Carbon
    {
        $prepAndDelivery = max(0, $preparationMinutes ?? self::PREP_MINUTES) + max(0, $durationMinutes);
        $arrival = $start->copy()->addMinutes($prepAndDelivery);
        if ($arrival->gt($start->copy()->setTime(self::RESTAURANT_CLOSE_HOUR, 0, 0))) {
            $nextStart = $start->copy()->addDay()->setTime(self::PREPARATION_OPEN_HOUR, 0, 0);
            $arrival = $nextStart->addMinutes($prepAndDelivery);
        }

        return self::ceilToMinute($arrival);
    }

    /** Giống isPreferredArrivalTooEarly nhưng theo quy tắc sửa đơn. Hẹn sau 22:00 thì không coi là quá sớm. */
    public static function isPreferredArrivalTooEarlyForEdit(?string $preferredTime, int $durationMinutes, Carbon $now, ?int $preparationMinutes = null): bool
    {
        if (!$preferredTime) {
            return false;
        }

        $preferredAt = self::preferredArrivalForEdit($preferredTime, $now);
        if ($preferredAt->gt($preferredAt->copy()->setTime(self::RESTAURANT_CLOSE_HOUR, 0, 0))) {
            return false;
        }

        return $preferredAt->lt(self::earliestArrivalForEdit($now, $durationMinutes, $preparationMinutes, $preferredTime));
    }

    /** Lịch dự kiến khi sửa đơn (không lưu DB), kèm giờ tới sớm nhất theo quy tắc sửa. */
    public static function previewEditSchedule(int $durationMinutes, ?string $preferredTime, ?Carbon $now = null, ?int $preparationMinutes = null): array
    {
        $now = ($now ?? now())->copy();

        $draft = new self([
            'estimated_duration_minutes' => $durationMinutes,
            'preferred_delivery_time' => $preferredTime,
        ]);
        $draft->applyCookingSchedule($now, $preparationMinutes);

        return [
            'cooking_at' => $draft->cooking_at?->toIso8601String(),
            'ship_at' => $draft->ship_at?->toIso8601String(),
            'estimated_completion_at' => $draft->estimated_completion_at?->toIso8601String(),
            'earliest_arrival_at' => self::earliestArrivalForEdit($now, $durationMinutes, $preparationMinutes, $preferredTime)->toIso8601String(),
            'preferred_time_too_early' => self::isPreferredArrivalTooEarlyForEdit($preferredTime, $durationMinutes, $now, $preparationMinutes),
            'estimated_notice' => 'Estimated times only; actual preparation and delivery progress require staff confirmation.',
        ];
    }

    /** Assign estimated kitchen, dispatch and arrival times; physical status remains staff-confirmed. */
    public function applyCookingSchedule(Carbon $paidAt, ?int $preparationMinutes = null): void
    {
        $duration = (int) ($this->estimated_duration_minutes ?? 30);
        $prepMinutes = $preparationMinutes ?? self::preparationMinutesForOrder($this->order);
        if (!$this->preferred_delivery_time) {
            $this->preparation_estimated_at = null;
            $this->cooking_at = null;
            $this->ship_at = null;
            $this->estimated_completion_at = null;
            $this->paid_at = $this->paid_at ?? $paidAt;
            return;
        }
        if ($this->preferred_delivery_time) {
            $preferred = $paidAt->copy()->setTimeFromTimeString((string) $this->preferred_delivery_time);
            if ($preferred->lte($paidAt)) $preferred->addDay();
            if ($preferred->gt($preferred->copy()->setTime(self::RESTAURANT_CLOSE_HOUR, 0, 0))) {
                $cookAt = self::earliestPreparationStartAt($paidAt->copy()->addDay());
            } else {
                $earliestCook = $preferred->copy()->startOfDay()->setTime(self::PREPARATION_OPEN_HOUR, 0, 0);
                if ($preferred->isSameDay($paidAt)) {
                    $earliestCook = self::earliestPreparationStartAt($paidAt);
                }
                $cookAt = $preferred->copy()->subMinutes($prepMinutes + $duration);
                if ($cookAt->lt($earliestCook)) $cookAt = $earliestCook->copy();
            }
        } else {
            $cookAt = self::earliestPreparationStartAt($paidAt);
        }
        $estimatedArrival = $cookAt->copy()->addMinutes($prepMinutes + $duration);
        $closing = $cookAt->copy()->setTime(self::RESTAURANT_CLOSE_HOUR, 0, 0);
        if ($estimatedArrival->gt($closing)) {
            $cookAt = $cookAt->copy()->addDay()->setTime(self::PREPARATION_OPEN_HOUR, 0, 0);
        }

        $cookAt = self::ceilToMinute($cookAt);
        $shipAt = $cookAt->copy()->addMinutes($prepMinutes);
        $this->preparation_estimated_at = $cookAt;

        $this->paid_at = $this->paid_at ?? $paidAt;
        $this->cooking_at = $cookAt;
        $this->ship_at = $shipAt;
        $this->estimated_completion_at = $shipAt->copy()->addMinutes($duration);
    }

    // ============================================
    // JOB TỰ CHẠY (scheduler mỗi phút + gọi lúc tải trang)
    // ============================================

    /**
     * Tự động chuyển các đơn đang giao (shipping) đã hết thời gian đếm ngược dự kiến
     * sang trạng thái đã hoàn thành.
     */
    public static function autoCompleteExpired(): void
    {
        // Compatibility no-op. Only an authorized courier can confirm delivery outcome.
    }

    /**
     * scheduled -> preparing (tới cooking_at: trừ kho, gửi mail)
     * preparing -> shipping (tới ship_at).
     * Gọi nhiều lần vẫn an toàn: mỗi lần chuyển trạng thái nằm trong transaction có khóa dòng.
     */
    public static function autoStartReady(): void
    {
        // Compatibility no-op. Kitchen and dispatch transitions require staff actions.
    }

    protected static function startCookingDue(): void
    {
        static::where('delivery_status', 'scheduled')
            ->where('D_payment_status', 'paid')
            ->whereNotNull('cooking_at')
            ->where('cooking_at', '<=', now())
            ->pluck('delivery_id')
            ->each(function ($deliveryId): void {
                $started = null;

                try {
                    DB::transaction(function () use ($deliveryId, &$started): void {
                        $locked = static::whereKey($deliveryId)->lockForUpdate()->first();
                        if (!$locked || $locked->delivery_status !== 'scheduled' || $locked->D_payment_status !== 'paid') {
                            return;
                        }

                        $locked->update(['delivery_status' => 'preparing']);

                        if ($locked->order) {
                            Stock::consumeForOrder($locked->order, $locked->cooking_at->toDateString());
                        }

                        $started = $locked;
                    });
                } catch (\Throwable $e) {
                    Log::error('Bắt đầu nấu đơn ship thất bại', [
                        'delivery_id' => $deliveryId,
                        'error' => $e->getMessage(),
                    ]);
                    return;
                }

                if ($started) {
                    static::sendCookingStartedMail($started);
                }
            });
    }

    protected static function startShippingDue(): void
    {
        static::where('delivery_status', 'preparing')
            ->whereNotNull('ship_at')
            ->where('ship_at', '<=', now())
            ->pluck('delivery_id')
            ->each(function ($deliveryId): void {
                DB::transaction(function () use ($deliveryId): void {
                    $locked = static::whereKey($deliveryId)->lockForUpdate()->first();
                    if (!$locked || $locked->delivery_status !== 'preparing') {
                        return;
                    }

                    // Dùng giờ đã lên lịch (ship_at) để giờ tới không bị lệch dù job chạy trễ.
                    $locked->update([
                        'delivery_status' => 'shipping',
                        'delivery_started_at' => $locked->ship_at,
                    ]);
                });
            });
    }

    protected static function sendCookingStartedMail(self $delivery): void
    {
        try {
            $delivery->loadMissing('order.bill', 'order.user');
            $bill = $delivery->order?->bill;
            $user = $delivery->order?->user;

            if (!$user) {
                return;
            }

            $arrival = $delivery->estimated_completion_at?->format('H:i d/m/Y') ?? '—';
            $billLabel = $bill ? ", mã hóa đơn {$bill->bill_id}" : '';
            $dispatch = $delivery->ship_at?->format('H:i d/m/Y') ?? '—';
            $message = "Nhà hàng đã bắt đầu chuẩn bị đơn đặt ship của bạn{$billLabel}. "
                . "Giờ bắt đầu giao dự kiến là {$dispatch}; dự kiến tới nơi lúc {$arrival}. Đây là các mốc ước tính.";
            $language = PreferredLanguage::forUser($user);
            $notifications = app(UserNotificationService::class);
            $notifications->record(
                $user,
                'delivery_preparing',
                'Đơn giao hàng đang được chuẩn bị',
                $message,
                "delivery-preparing:{$delivery->delivery_id}"
            );

            if (
                $bill
                && $user->email
                && $notifications->isEnabled($user, 'delivery_preparing', 'email')
            ) {
                $bodyLine = $language === 'en'
                    ? "We have started preparing your delivery order, invoice <strong>{$bill->bill_id}</strong>. "
                        . "Estimated dispatch is <strong>{$dispatch}</strong>; estimated arrival is <strong>{$arrival}</strong>. These are estimates."
                    : "Nhà hàng đã bắt đầu chuẩn bị đơn hàng đặt ship của quý khách, mã hóa đơn là <strong>{$bill->bill_id}</strong>. "
                        . "Giờ bắt đầu giao dự kiến là <strong>{$dispatch}</strong>; giờ tới dự kiến là <strong>{$arrival}</strong>. Đây là các mốc ước tính.";
                Mail::to($user->email)->queue(new OrderNotificationMail($bill, $bodyLine, $language));
            }
        } catch (\Throwable $e) {
            Log::error('Gửi mail bắt đầu chuẩn bị đơn ship thất bại: ' . $e->getMessage());
        }
    }
}
