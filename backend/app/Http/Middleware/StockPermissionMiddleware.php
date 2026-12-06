<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StockPermissionMiddleware
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        if ($user && ($user->role === 'admin' || ($user->role === 'staff' && in_array($permission, $user->stock_permissions ?? [], true)))) {
            return $next($request);
        }
        return response()->json(['code' => 'stock_permission_required', 'message' => 'Stock permission required.'], 403);
    }
}
