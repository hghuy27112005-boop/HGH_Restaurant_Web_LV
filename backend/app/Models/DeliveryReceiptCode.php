<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryReceiptCode extends Model
{
    public const TTL_MINUTES = 5;
    public const MAX_FAILED_ATTEMPTS = 5;
    public const RESEND_COOLDOWN_SECONDS = 60;
    protected $fillable = [
        'delivery_id', 'code_hash', 'generation', 'failed_attempts', 'sent_at', 'expires_at',
        'invalidated_at', 'verified_at', 'last_actor_id',
    ];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'sent_at' => 'datetime',
        'expires_at' => 'datetime',
        'invalidated_at' => 'datetime',
        'verified_at' => 'datetime',
    ];

    public function delivery()
    {
        return $this->belongsTo(Delivery::class, 'delivery_id', 'delivery_id');
    }
}
