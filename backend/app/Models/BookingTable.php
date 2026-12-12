<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingTable extends Model
{
    /** Canonical booking state names persisted in booking_tables.booking_status. */
    private const CANONICAL_STATUS = [
        'waiting_approval' => 'Waiting_approval',
        'rejected' => 'Rejected',
        'scheduled' => 'Scheduled',
        'preparing' => 'Preparing',
        'prepared' => 'Prepared',
        'diner_arrived' => 'Diner_arrived',
        'dining' => 'Dining',
        'completed' => 'Completed',
        'guest_left' => 'Guest_left',
        'compensated' => 'Compensated',
        'no_show' => 'No_show',
    ];

    protected $table = 'booking_tables';

    protected $primaryKey = 'booking_id';
    public $incrementing = false;
    protected $keyType = 'string';

    public $timestamps = true;

    protected $fillable = [
        'booking_id',
        'booking_stt',
        'order_id',
        'table_number',
        'restaurant_table_id',
        'booking_date',
        'start_time',
        'end_time',
        'B_payment_status',
        'booking_status',
        'preparation_estimated_at', 'preparation_started_at', 'prep_confirmed_at', 'ready_at',
        'guest_arrived_at', 'customer_arrival_reported_at', 'customer_leave_reported_at', 'transfer_requested_at', 'no_show_at', 'served_at', 'guest_left_at', 'table_ready_at', 'reviewed_at',
    ];

    protected $casts = [
        'table_number' => 'integer',
        'restaurant_table_id' => 'integer',
        'booking_date' => 'date',
        'start_time'   => 'string',
        'end_time'     => 'string',
        'created_at'   => 'datetime',
        'updated_at'   => 'datetime',
        'preparation_estimated_at' => 'datetime', 'preparation_started_at' => 'datetime',
        'ready_at' => 'datetime', 'prep_confirmed_at' => 'datetime', 'guest_arrived_at' => 'datetime', 'customer_arrival_reported_at' => 'datetime', 'customer_leave_reported_at' => 'datetime', 'transfer_requested_at' => 'datetime', 'no_show_at' => 'datetime', 'served_at' => 'datetime',
        'guest_left_at' => 'datetime', 'table_ready_at' => 'datetime', 'reviewed_at' => 'datetime',
    ];

    /** Keep application/API slugs stable while storing the requested canonical names in the database. */
    public function getBookingStatusAttribute($value): ?string
    {
        if ($value === null) return null;
        $lower = array_change_key_case(array_flip(self::CANONICAL_STATUS), CASE_LOWER);
        return $lower[strtolower((string) $value)] ?? (string) $value;
    }

    public function setBookingStatusAttribute($value): void
    {
        if ($value === null) {
            $this->attributes['booking_status'] = null;
            return;
        }
        $this->attributes['booking_status'] = self::CANONICAL_STATUS[strtolower((string) $value)] ?? $value;
    }

    public static function persistedStatuses(array $statuses): array
    {
        return array_map(fn ($status) => self::CANONICAL_STATUS[strtolower((string) $status)] ?? $status, $statuses);
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id', 'order_id');
    }

    public function restaurantTable()
    {
        return $this->belongsTo(RestaurantTable::class, 'restaurant_table_id', 'restaurant_table_id');
    }

    // ============================================
    // TRẠNG THÁI THEO THỜI GIAN (giống đơn ship)
    // scheduled (đã thanh toán) -> preparing (60' trước giờ đến) -> completed (tới giờ đến)
    // ============================================

    /** Informational visit reminder before the booking; kitchen timing uses the per-order estimate. */
    public const VISIT_REMINDER_MINUTES = 60;

    public function startsAt(): \Carbon\Carbon
    {
        return \Carbon\Carbon::parse($this->booking_date->format('Y-m-d') . ' ' . $this->start_time);
    }

    /** preparing -> completed khi tới giờ đến (đổi start_time thành end_time nếu muốn tới giờ về). Gọi nhiều lần vẫn an toàn. */
    public static function autoCompleteStarted(): void
    {
        // Kept as a compatibility no-op: physical booking progress is staff-confirmed.
    }

}
