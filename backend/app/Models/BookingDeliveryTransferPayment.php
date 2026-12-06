<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingDeliveryTransferPayment extends Model
{
    protected $table = 'booking_delivery_transfer_payments';
    protected $primaryKey = 'transfer_payment_id';
    protected $fillable = [
        'transfer_id', 'payment_method', 'payment_type', 'amount', 'provider_amount', 'status',
        'idempotency_key', 'txn_ref', 'provider_transaction_no', 'refund_reference', 'create_date', 'expires_at', 'paid_at', 'refunded_at', 'actor_id', 'refunded_by',
    ];
    protected $casts = [
        'amount' => 'integer', 'provider_amount' => 'integer', 'expires_at' => 'datetime', 'paid_at' => 'datetime', 'refunded_at' => 'datetime',
    ];

    public function transfer()
    {
        return $this->belongsTo(BookingDeliveryTransfer::class, 'transfer_id', 'transfer_id');
    }
}
