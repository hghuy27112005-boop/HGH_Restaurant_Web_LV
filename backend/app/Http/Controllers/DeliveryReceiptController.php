<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Models\DeliveryReceiptCode;
use App\Models\Order;
use App\Models\OrderWorkflowEvent;
use App\Support\PreferredLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeliveryReceiptController extends Controller
{
    public function assigned(Request $request)
    {
        $courier = $request->user();
        abort_unless($courier->role === 'staff', 403);
        if (!$courier->hasOrderTaskPermission('courier')) return response()->json(['data' => []]);

        $rows = Delivery::where('courier_user_id', $courier->user_id)
            ->where('D_payment_status', 'paid')
            ->with('order.user', 'order.bill', 'order.items.dish')
            ->orderByDesc('created_at')->get();
        $rows->each(function (Delivery $delivery) {
            $delivery->setAttribute('receipt_verified_at', DeliveryReceiptCode::where('delivery_id', $delivery->delivery_id)
                ->whereNotNull('verified_at')->value('verified_at'));
        });

        return response()->json(['data' => $rows]);
    }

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

            $receipt = DeliveryReceiptCode::where('delivery_id', $deliveryId)
                ->whereNotNull('verified_at')->lockForUpdate()->first();
            if (!$receipt) {
                return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en'
                    ? 'The courier must verify the receipt code first.'
                    : 'Shipper cần xác minh OTP trước khi bạn xác nhận nhận hàng.'], 409);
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

    public function reportNotReceived(Request $request, string $deliveryId)
    {
        $actorId = (int) $request->user()->user_id;
        return DB::transaction(function () use ($deliveryId, $actorId, $request) {
            $delivery = Delivery::with('order')->whereKey($deliveryId)->lockForUpdate()->firstOrFail();
            abort_unless((int) $delivery->order?->user_id === $actorId, 403);
            if (!in_array($delivery->delivery_status, ['shipping', 'awaiting_receipt_otp', 'awaiting_customer'], true)) {
                return response()->json(['message' => PreferredLanguage::fromRequest($request) === 'en'
                    ? 'This delivery is not awaiting receipt confirmation.'
                    : 'Đơn giao này chưa ở bước xác nhận khách đã nhận hàng.'], 409);
            }

            $at = now();
            $fromState = $delivery->delivery_status;
            DeliveryReceiptCode::where('delivery_id', $deliveryId)->whereNull('invalidated_at')->update([
                'invalidated_at' => $at,
                'last_actor_id' => $actorId,
                'updated_at' => $at,
            ]);
            $delivery->delivery_status = 'delivery_exception';
            $delivery->rejection_reason = 'Customer reported that the order was not received; dispatcher review required.';
            $delivery->save();
            OrderWorkflowEvent::create([
                'order_id' => $delivery->order_id,
                'target_type' => 'delivery',
                'target_id' => $delivery->delivery_id,
                'action' => 'customer_report_not_received',
                'from_state' => $fromState,
                'to_state' => 'delivery_exception',
                'reason' => 'Customer reported non-receipt.',
                'actor_id' => $actorId,
                'created_at' => $at,
            ]);
            return response()->json(['status' => 'success', 'delivery_status' => 'delivery_exception']);
        });
    }
}
