<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Models\OrderWorkflowEvent;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CourierDeliveryController extends Controller
{
    private function authorizeCourier(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $user->hasOrderTaskPermission('courier'), 403);
        abort_unless(!$user->isLocked(), 403);
        return $user;
    }

    public function index(Request $request)
    {
        $courier = $this->authorizeCourier($request);
        $active = Delivery::query()
            ->where('courier_user_id', $courier->user_id)
            ->whereIn('delivery_status', ['prepared', 'shipping', 'awaiting_customer'])
            ->with('order.user', 'order.bill', 'order.items.dish')
            ->first();
        $queue = collect();
        if (!$active) {
            $queue = Delivery::query()
                ->where('delivery_status', 'prepared')
                ->whereNotNull('courier_dispatch_published_at')
                ->whereNull('courier_user_id')
                ->where('D_payment_status', 'paid')
                ->with('order.user', 'order.bill', 'order.items.dish')
                ->orderBy('courier_dispatch_published_at')
                ->orderBy('created_at')
                ->get();
        }
        return response()->json(['active' => $active, 'queue' => $queue]);
    }

    public function claim(Request $request, string $deliveryId)
    {
        $courier = $this->authorizeCourier($request);
        return DB::transaction(function () use ($courier, $deliveryId) {
            User::whereKey($courier->user_id)->lockForUpdate()->firstOrFail();
            $busy = Delivery::where('courier_user_id', $courier->user_id)
                ->whereIn('delivery_status', ['prepared', 'shipping', 'awaiting_customer'])
                ->lockForUpdate()->exists();
            if ($busy) return response()->json(['message' => 'Complete the active delivery before claiming another.'], 409);

            $delivery = Delivery::with('order.user', 'order.bill')->whereKey($deliveryId)->lockForUpdate()->firstOrFail();
            if ($delivery->delivery_status !== 'prepared' || !$delivery->courier_dispatch_published_at || $delivery->courier_user_id || $delivery->D_payment_status !== 'paid') {
                return response()->json(['message' => 'This delivery is no longer available.'], 409);
            }
            $delivery->courier_user_id = $courier->user_id;
            $delivery->courier_assigned_at = now();
            $delivery->save();
            OrderWorkflowEvent::create([
                'order_id' => $delivery->order_id, 'target_type' => 'delivery', 'target_id' => $delivery->delivery_id,
                'action' => 'courier_claimed', 'from_state' => 'prepared', 'to_state' => 'prepared',
                'actor_id' => $courier->user_id, 'created_at' => now(),
            ]);
            $this->notifyAdmins($delivery, 'courier_claimed');
            return response()->json(['status' => 'success', 'data' => $delivery->fresh(['order.user', 'order.bill', 'order.items.dish'])]);
        });
    }

    public function arrived(Request $request, string $deliveryId)
    {
        $courier = $this->authorizeCourier($request);
        return DB::transaction(function () use ($courier, $deliveryId) {
            $delivery = Delivery::with('order.user', 'order.bill')->whereKey($deliveryId)->lockForUpdate()->firstOrFail();
            abort_unless((int) $delivery->courier_user_id === (int) $courier->user_id, 403);
            if ($delivery->delivery_status !== 'shipping' || !$delivery->delivery_started_at) {
                return response()->json(['message' => 'Only a delivery in progress can report arrival.'], 409);
            }
            if ($delivery->courier_arrived_at) return response()->json(['status' => 'success', 'data' => $delivery]);
            $delivery->courier_arrived_at = now();
            $delivery->save();
            OrderWorkflowEvent::create([
                'order_id' => $delivery->order_id, 'target_type' => 'delivery', 'target_id' => $delivery->delivery_id,
                'action' => 'courier_arrived', 'from_state' => 'shipping', 'to_state' => 'shipping',
                'actor_id' => $courier->user_id, 'created_at' => $delivery->courier_arrived_at,
            ]);
            $this->notifyAdmins($delivery, 'courier_arrived');
            return response()->json(['status' => 'success', 'data' => $delivery->fresh(['order.user', 'order.bill', 'order.items.dish'])]);
        });
    }

    private function notifyAdmins(Delivery $delivery, string $type): void
    {
        $billId = (string) ($delivery->order?->bill?->bill_id ?? $delivery->order_id);
        $username = $delivery->order?->user?->username ?? 'Unknown';
        foreach (User::where('role', 'admin')->get(['user_id', 'preferred_language']) as $admin) {
            $payload = json_encode([
                'kind' => 'delivery',
                'delivery_id' => $delivery->delivery_id,
                'bill_id' => $billId,
                'username' => $username,
                'courier' => 'unknown',
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            UserNotification::firstOrCreate(
                ['event_key' => "{$type}:{$delivery->delivery_id}:{$admin->user_id}"],
                [
                    'user_id' => $admin->user_id,
                    'type' => $type,
                    'title' => $payload,
                    'message' => $payload,
                ]
            );
        }
    }
}
