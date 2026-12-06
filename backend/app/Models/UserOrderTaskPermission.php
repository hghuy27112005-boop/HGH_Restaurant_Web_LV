<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserOrderTaskPermission extends Model
{
    protected $table = 'user_order_task_permissions';
    protected $primaryKey = 'permission_id';
    protected $fillable = ['user_id', 'permissions', 'updated_by'];
    protected $casts = ['permissions' => 'array'];
}
