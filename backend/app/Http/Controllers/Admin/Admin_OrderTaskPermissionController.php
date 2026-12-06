<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserOrderTaskPermission;
use Illuminate\Http\Request;

class Admin_OrderTaskPermissionController extends Controller
{
    public function couriers()
    {
        abort_unless(request()->user()?->hasOrderTaskPermission('dispatch'), 403);
        $rows = UserOrderTaskPermission::whereJsonContains('permissions', 'courier')->pluck('user_id');
        return response()->json(['data' => User::whereIn('user_id', $rows)->where('role', 'staff')
            ->where(function ($q) { $q->whereNull('locked_until')->orWhere('locked_until', '<=', now()); })
            ->orderBy('username')->get(['user_id', 'username'])]);
    }

    public function update(Request $request, int $userId)
    {
        abort_unless($request->user()?->role === 'admin', 403);
        $data = $request->validate([
            'permissions' => ['required', 'array'],
            'permissions.*' => ['required', 'in:kitchen,dispatch,courier'],
        ]);
        $staff = User::whereKey($userId)->where('role', 'staff')->firstOrFail();
        $row = UserOrderTaskPermission::updateOrCreate(
            ['user_id' => $staff->user_id],
            ['permissions' => array_values(array_unique($data['permissions'])), 'updated_by' => $request->user()->user_id],
        );
        return response()->json(['data' => ['user_id' => $staff->user_id, 'permissions' => $row->permissions]]);
    }
}
