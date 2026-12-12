<?php

namespace Database\Seeders;

use App\Models\Bill;
use App\Models\Delivery;
use App\Models\Dish;
use App\Models\Ingredient;
use App\Models\IngredientStockLot;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Stock;
use App\Models\User;
use App\Services\InventoryLedgerService;
use App\Services\OrderCodeGenerator;
use App\Services\TieredRecipeService;
use App\Support\StockDecimal as D;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DemoCourierSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $courier = User::where('username', 'DemoCourier')->firstOrFail();
            $customer = User::where('username', 'DemoCustomer05')->firstOrFail();
            if (Bill::where('user_id', $customer->user_id)->where('vnp_txn_ref', 'like', 'DEMO-COURIER-%')->exists()) {
                return;
            }
            $dish = Dish::where('is_active', true)->orderBy('dish_id')->firstOrFail();
            $date = now()->toDateString();
            $datePart = now()->format('dmy');
            $generator = new OrderCodeGenerator;

            $orderSequence = (int) (DB::table('orders')->where('order_id', 'like', $datePart.'%')
                ->selectRaw('MAX(CAST(RIGHT(order_id, 3) AS INTEGER)) as max_seq')->value('max_seq') ?? 0) + 1;
            $orderId = $generator->generateOrderId($date, $orderSequence);
            $orderStt = (int) (DB::table('orders')->max('order_stt') ?? 0) + 1;
            $deliverySequence = (int) (DB::table('deliveries')->where('delivery_id', 'like', $datePart.'2%')
                ->selectRaw('MAX(CAST(RIGHT(delivery_id, 3) AS INTEGER)) as max_seq')->value('max_seq') ?? 0) + 1;
            $deliveryId = $generator->generateDeliveryId($date, $deliverySequence);
            $unitPrice = (int) ($dish->price ?? 0);
            $snapshot = app(TieredRecipeService::class)->orderQuantitySnapshot($dish, 'standard', null, (int) $customer->user_id);
            // Earlier demo orders may have reserved all stock for the first dish.
            // Replenish through explicit synthetic receipts, never by changing balances.
            $inventory = app(InventoryLedgerService::class);
            foreach ($snapshot as $line) {
                $ingredient = Ingredient::whereKey($line['ingredient_id'])->lockForUpdate()->firstOrFail();
                $missing = D::sub($line['quantity'], $inventory->availableStockQuantity($ingredient->ingredient_id));
                if (D::cmp($missing, 0) <= 0) {
                    continue;
                }
                $sourceLot = IngredientStockLot::whereHas('stock', fn ($query) => $query->where('ingredient_id', $ingredient->ingredient_id))
                    ->whereNotNull('cost_per_stock_unit')->orderByDesc('inventory_lot_id')->firstOrFail();
                $purchaseQuantity = (string) BigDecimal::of($missing)->dividedBy($ingredient->purchase_to_stock_factor, 3, RoundingMode::CEILING);
                $received = D::mul($purchaseQuantity, $ingredient->purchase_to_stock_factor);
                $inventory->receivePurchase(
                    $ingredient->ingredient_id, $purchaseQuantity, $ingredient->purchase_unit,
                    D::mul($received, $sourceLot->cost_per_stock_unit, 2),
                    (int) User::where('role', 'admin')->value('user_id'),
                    'DEMO-COURIER-RESTOCK-'.$date, 'DEMO-COURIER-'.$ingredient->ingredient_id,
                    now()->addMonths(6)->toDateString(),
                    'Demo-only replenishment for courier fixture / Nhập bổ sung minh họa cho đơn shipper demo, không phải mua hàng thật'
                );
            }
            $at = now();

            $order = Order::create([
                'order_id' => $orderId,
                'order_stt' => $generator->generateOrderStt($orderStt),
                'user_id' => $customer->user_id,
                'order_type' => 'delivery',
                'subtotal_price' => $unitPrice,
                'created_at' => $at,
            ]);
            OrderItem::create([
                'order_id' => $orderId,
                'dish_id' => $dish->dish_id,
                'quantity' => 1,
                'unit_price' => $unitPrice,
                'price_tier' => 'standard',
                'ingredient_quantities_snapshot' => $snapshot,
            ]);
            Delivery::create([
                'delivery_id' => $deliveryId,
                'order_id' => $orderId,
                'address' => 'Địa chỉ demo shipper · Demo delivery address',
                'distance_km' => 1.2,
                'estimated_duration_minutes' => 15,
                'preferred_delivery_time' => null,
                'shipping_fee' => 0,
                'D_payment_status' => 'paid',
                'delivery_status' => 'prepared',
                'paid_at' => $at,
                'preparation_started_at' => $at->copy()->subMinutes(15),
                'ready_at' => $at,
                'courier_dispatch_published_at' => $at,
                'created_at' => $at,
            ]);
            Bill::create([
                'bill_id' => $deliveryId,
                'order_id' => $orderId,
                'user_id' => $customer->user_id,
                'total_price' => $unitPrice,
                'payment_method' => 'vnpay',
                'payment_confirmed_at' => $at,
                'vnp_txn_ref' => 'DEMO-COURIER-'.$date,
                'created_at' => $at,
            ]);

            $order->load('items');
            Stock::reserveForOrder($order, $date, (int) $courier->user_id);
            Stock::consumeReservationForOrder($order, (int) $courier->user_id);
        });

        $this->command?->info('Seeded the DemoCourier account and one paid demo delivery published to the courier queue.');
    }
}
