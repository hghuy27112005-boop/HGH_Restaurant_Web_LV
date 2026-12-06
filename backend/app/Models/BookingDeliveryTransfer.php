<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingDeliveryTransfer extends Model
{
    protected $table = 'booking_delivery_transfers';
    protected $primaryKey = 'transfer_id';
    protected $fillable = [
        'order_id', 'requested_by', 'status', 'address', 'distance_km', 'estimated_duration_minutes',
        'destination_lat', 'destination_lng', 'deadline_at', 'reviewed_by', 'requested_at',
        'reviewed_at', 'decision_reason',
        'request_reason', 'previous_booking_status', 'estimated_delivery_start_at', 'estimated_arrival_at',
    ];
    protected $casts = [
        'distance_km' => 'float', 'estimated_duration_minutes' => 'integer',
        'destination_lat' => 'float', 'destination_lng' => 'float', 'deadline_at' => 'datetime',
        'requested_at' => 'datetime', 'reviewed_at' => 'datetime',
        'estimated_delivery_start_at' => 'datetime', 'estimated_arrival_at' => 'datetime',
    ];
    public function order() { return $this->belongsTo(Order::class, 'order_id', 'order_id'); }
    public function requester() { return $this->belongsTo(User::class, 'requested_by', 'user_id'); }
}
