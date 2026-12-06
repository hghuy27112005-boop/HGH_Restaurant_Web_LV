<?php

namespace App\Http\Controllers;

use App\Models\SaleOffEvent;
use Illuminate\Http\Request;

class SaleOffEventController extends Controller
{
    /**
     * Danh sách sự kiện dành cho khách đã đăng nhập.
     */
    public function index(Request $request)
    {
        $query = SaleOffEvent::query();

        if ($request->boolean('active_only')) {
            $now = now();
            $query->where('start_time', '<=', $now)
                  ->where('end_time', '>=', $now);
        }

        return response()->json([
            'data' => $query->orderByDesc('start_time')->get(),
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /**
     * Chi tiết 1 sale off event (public).
     */
    public function show(SaleOffEvent $saleOffEvent)
    {
        return response()->json([
            'data' => $saleOffEvent,
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

}
