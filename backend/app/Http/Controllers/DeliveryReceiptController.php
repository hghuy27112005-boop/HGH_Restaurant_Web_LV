<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Models\OrderWorkflowEvent;
use App\Support\PreferredLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeliveryReceiptController extends Controller
{
    public function confirmReceived(Request $request, string $deliveryId)
    {
        $actorId = (int) $request->user()->user_id;

        return DB::transaction(function () use ($deliveryId, $actorId, $request) {
            $delivery = Delivery::with('order')->whereKey($deliveryId)->lockForUpdate()->firstOrFail();
            abort_unless((int) $delivery->order?->user_id === $actorId, 403);

            if ($delivery->delivery_status !== 'awaiting_customer') {
                return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en'
                    ? 'This delivery is not waiting for your receipt confirmation.'
                    : 'Đơn ship chưa ở bước chờ bạn xác nhận đã nhận hàng.'], 409);
            }

            $at = now();
            $delivery->delivery_status = 'completed';
            $delivery->delivered_at = $at;
            $delivery->save();
            OrderWorkflowEvent::create([
                'order_id' => $delivery->order_id,
                'target_type' => 'delivery',
                'target_id' => $delivery->delivery_id,
                'action' => 'customer_confirmed_received',
                'from_state' => 'awaiting_customer',
                'to_state' => 'completed',
                'actor_id' => $actorId,
                'created_at' => $at,
            ]);

            app(\App\Services\DishRankingService::class)->recompute();

            return response()->json(['status' => 'success', 'delivery_status' => 'completed']);
        });
    }

}
