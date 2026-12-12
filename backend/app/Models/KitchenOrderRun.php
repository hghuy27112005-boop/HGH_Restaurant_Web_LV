<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KitchenOrderRun extends Model
{
    protected $table = 'kitchen_order_runs';
    protected $primaryKey = 'order_id';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'order_id', 'status', 'demand_at', 'dispatched_at', 'dispatched_by',
        'accepted_at', 'accepted_by', 'completed_at', 'completed_by', 'stock_issue',
    ];

    protected $casts = [
        'demand_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'accepted_at' => 'datetime',
        'completed_at' => 'datetime',
        'stock_issue' => 'array',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id', 'order_id');
    }
}
