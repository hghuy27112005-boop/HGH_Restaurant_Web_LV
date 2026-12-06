<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderWorkflowEvent extends Model
{
    protected $table = 'order_workflow_events';
    protected $primaryKey = 'workflow_event_id';
    public $timestamps = false;
    protected $fillable = ['order_id', 'target_type', 'target_id', 'action', 'from_state', 'to_state', 'reason', 'actor_id', 'created_at'];
    protected $casts = ['created_at' => 'datetime'];
}
