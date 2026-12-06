<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingTable extends Model
{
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
