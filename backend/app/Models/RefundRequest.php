<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RefundRequest extends Model
{
    protected $table = 'refund_requests';
    protected $primaryKey = 'refund_request_id';

    protected $fillable = [
        'order_id', 'user_id', 'refund_method', 'status', 'amount', 'customer_cancelled',
        'source_payment_method', 'request_reason', 'bank_account_number', 'bank_name', 'account_holder_name', 'idempotency_key', 'payment_reference', 'failure_reason',
        'requested_by', 'processed_by', 'refunded_by', 'requested_at', 'processing_at', 'completed_at', 'refunded_at', 'received_at', 'failed_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2', 'customer_cancelled' => 'boolean',
        'requested_at' => 'datetime', 'processing_at' => 'datetime',
        'completed_at' => 'datetime', 'refunded_at' => 'datetime', 'received_at' => 'datetime', 'failed_at' => 'datetime',
    ];

    public function order() { return $this->belongsTo(Order::class, 'order_id', 'order_id'); }
    public function user() { return $this->belongsTo(User::class, 'user_id', 'user_id'); }
    public function requester() { return $this->belongsTo(User::class, 'requested_by', 'user_id'); }
    public function processor() { return $this->belongsTo(User::class, 'processed_by', 'user_id'); }
}
