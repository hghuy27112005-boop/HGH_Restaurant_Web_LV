<?php

namespace Tests\Feature;

use App\Exceptions\StockUnavailableException;
use App\Models\Ingredient;
use App\Models\IngredientReservation;
use App\Models\IngredientReservationAllocation;
use App\Models\IngredientStock;
use App\Models\IngredientStockLot;
use App\Models\IngredientStockTransaction;
use App\Models\Dish;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\InventoryLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryLedgerServiceTest extends TestCase
{
    use RefreshDatabase;

    private Ingredient $ingredient;
    private InventoryLedgerService $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ledger = app(InventoryLedgerService::class);
        $this->ingredient = Ingredient::create([
            'ingredient_key' => 'test-rice', 'ingredient_name' => 'Rice', 'ingredient_name_vi' => 'Gạo',
            'ingredient_group' => 'other', 'quantity_category' => 'fixed', 'quantity_unit' => 'g',
            'stock_kind' => 'solid', 'approval_status' => 'approved', 'purchase_unit' => 'kg',
            'purchase_to_stock_factor' => 1000, 'preparation_basis' => 'input_weight',
        ]);
    }

    public function test_purchase_receipt_converts_declared_unit_and_records_cost_snapshot(): void
    {
        $entry = $this->ledger->receivePurchase($this->ingredient->ingredient_id, 2, 'kg', 50000, null, 'INV-100');
        $this->assertSame('2000.000', $entry->stock->fresh()->quantity_left);
        $this->assertSame('25.000000', $entry->fresh()->cost_per_stock_unit);
        $this->assertSame('1000.0000', $entry->lot->purchase_to_stock_factor);
        $this->assertSame('receipt', $entry->transaction_type);
    }

    public function test_ingredient_details_include_cooking_issues_but_not_reservations(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->ledger->receivePurchase($this->ingredient->ingredient_id, 1, 'kg', 20000, null);
        $order = $this->order('DETAIL-COOKING');
        $this->ledger->reserve($order->order_id, [['ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 400, 'unit' => 'g']], null);
        $url = '/api/admin/stocks/ingredients/'.$this->ingredient->ingredient_id.'/details';
        $this->getJson($url)->assertOk()->assertJsonPath('receipts.total', 1)->assertJsonPath('issues.total', 0);
        $this->ledger->consume($order->order_id, null);
        $this->getJson($url)->assertOk()->assertJsonPath('issues.total', 1)->assertJsonPath('issues.data.0.type', 'consumption')->assertJsonPath('issues.data.0.quantity', '400.000000000')->assertJsonPath('issues.data.0.amount', '8000.00');
        $document = \App\Models\StockDocument::where('order_id', $order->order_id)->firstOrFail();
        foreach (['vi' => 'đã xuất nấu', 'en' => 'consumed for order'] as $language => $message) {
            $response = $this->withHeader('Accept-Language', $language)->postJson('/api/admin/stocks/documents/'.$document->id.'/transition', ['action' => 'reverse', 'reason' => 'Test correction'])->assertUnprocessable();
            $this->assertStringContainsString($message, $response->json('errors.document.0'));
            $this->assertStringContainsString($order->order_id, $response->json('errors.document.0'));
        }
        $this->assertSame('600.000', IngredientStock::first()->quantity_left);
        $this->assertSame(0, \App\Models\StockDocument::where('reverses_document_id', $document->id)->count());
    }

    public function test_three_kg_can_be_issued_with_12200_g_available_but_not_as_expired_stock(): void
    {
        $this->ledger->receivePurchase($this->ingredient->ingredient_id, 5, 'kg', 500000, null, expiryDate: today()->toDateString());
        $this->ledger->receivePurchase($this->ingredient->ingredient_id, 10, 'kg', 300000, null, expiryDate: today()->addMonths(6)->toDateString());
        $order = $this->order('PHO-AVAILABLE');
        $this->ledger->reserve($order->order_id, [['ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 2800, 'unit' => 'g']], null);
        $this->assertSame(12200.0, $this->ledger->availableStockQuantity($this->ingredient->ingredient_id));
        $used = [];
        $this->assertEquals(0, $this->ledger->previewIssue($this->ingredient->ingredient_id, '3000', 'internal_use', $used)['shortage']);
        $used = [];
        $this->assertEquals(3000, $this->ledger->previewIssue($this->ingredient->ingredient_id, '3000', 'waste_expired', $used)['shortage']);
        $this->ledger->issue($this->ingredient->ingredient_id, '3000', 'g', 'internal_use', null);
        $this->assertSame('12000.000', IngredientStock::first()->quantity_left);
    }

    public function test_issue_and_count_adjustment_record_reason_and_before_after(): void
    {
        $this->ledger->receivePurchase($this->ingredient->ingredient_id, 1, 'kg', 20000, null, null, 'EXPIRED-TEST', today()->subDay()->toDateString());
        $issue = $this->ledger->issue($this->ingredient->ingredient_id, 100, 'g', 'waste_expired', null);
        $this->assertSame('1000.000', $issue->quantity_before);
        $this->assertSame('900.000', $issue->quantity_after);
        $this->assertSame('issue', $issue->transaction_type);
        $this->assertSame('waste_expired', $issue->reason);
        $adjustment = $this->ledger->adjustToCount($this->ingredient->ingredient_id, 850, 'g', 'Counted unopened package', null);
        $this->assertSame('850.000', $adjustment->quantity_after);
        $this->assertSame('Counted unopened package', $adjustment->reason);
    }

    public function test_reservation_release_and_consumption_are_idempotent_and_never_overdraw(): void
    {
        $this->ledger->receivePurchase($this->ingredient->ingredient_id, 1, 'kg', 20000, null);
        $first = $this->order('INV-ORDER-1');
        $this->ledger->reserve($first->order_id, [['ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 400, 'unit' => 'g']], null);
        $this->ledger->reserve($first->order_id, [['ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 400, 'unit' => 'g']], null);
        $this->assertSame(1, IngredientReservation::where('order_id', $first->order_id)->where('status', 'active')->count());
        $this->ledger->consume($first->order_id, null);
        $this->ledger->consume($first->order_id, null);
        $this->assertSame('600.000', IngredientStock::where('ingredient_id', $this->ingredient->ingredient_id)->value('quantity_left'));
        $this->assertSame(1, IngredientStockTransaction::where('order_id', $first->order_id)->where('transaction_type', 'consumption')->count());

        $second = $this->order('INV-ORDER-2');
        $this->ledger->reserve($second->order_id, [['ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 500, 'unit' => 'g']], null);
        $this->ledger->release($second->order_id, 'Restaurant rejection', null);
        $this->ledger->release($second->order_id, 'Repeated rejection callback', null);
        $this->assertSame(0, IngredientReservation::where('order_id', $second->order_id)->where('status', 'active')->count());
        $this->assertSame('released', IngredientReservation::where('order_id', $second->order_id)->value('status'));
    }

    public function test_reservation_allocates_shared_ingredient_cost_to_each_order_item_and_duplicate_is_noop(): void
    {
        $this->ledger->receivePurchase($this->ingredient->ingredient_id, 1, 'kg', 20000, null, null, 'ITEM-COST-LOT');
        $order = $this->order('INV-ITEM-COST');
        $firstItem = $this->orderItem($order->order_id, 'Dish A');
        $secondItem = $this->orderItem($order->order_id, 'Dish B');
        $requirements = [
            ['order_item_id' => $firstItem->order_item_id, 'ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 300, 'unit' => 'g'],
            ['order_item_id' => $secondItem->order_item_id, 'ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 500, 'unit' => 'g'],
        ];

        $this->ledger->reserve($order->order_id, $requirements);
        $this->ledger->reserve($order->order_id, $requirements);
        $this->assertSame(1, IngredientReservation::where('order_id', $order->order_id)->count());
        $this->assertSame(2, IngredientReservationAllocation::where('reservation_id', IngredientReservation::where('order_id', $order->order_id)->value('reservation_id'))->count());

        $firstSnapshot = $this->ledger->orderItemCostSnapshot($firstItem->order_item_id);
        $secondSnapshot = $this->ledger->orderItemCostSnapshot($secondItem->order_item_id);
        $this->assertSame(6000.0, $firstSnapshot['total_cost']);
        $this->assertSame(10000.0, $secondSnapshot['total_cost']);
        $this->assertSame((int) $this->ingredient->ingredient_id, $firstSnapshot['allocations'][0]['ingredient_id']);
        $this->assertSame('LN-'.now()->format('Ymd').'-0001', $secondSnapshot['allocations'][0]['batch_code']);
        $this->assertSame('active', $firstSnapshot['allocations'][0]['status']);

        $this->ledger->consume($order->order_id);
        $firstConsumed = $this->ledger->orderItemCostSnapshot($firstItem->order_item_id);
        $secondConsumed = $this->ledger->orderItemCostSnapshot($secondItem->order_item_id);
        $this->assertSame(6000.0, $firstConsumed['consumed_total_cost']);
        $this->assertSame(10000.0, $secondConsumed['consumed_total_cost']);
        $this->assertSame('consumed', $firstConsumed['allocations'][0]['status']);
    }

    public function test_insufficient_reservation_and_invalid_units_fail_without_reserving(): void
    {
        $this->ledger->receivePurchase($this->ingredient->ingredient_id, 0.1, 'kg', 1000, null);
        $order = $this->order('INV-ORDER-3');
        try {
            $this->ledger->reserve($order->order_id, [['ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 200, 'unit' => 'g']], null);
            $this->fail('Insufficient stock should be rejected.');
        } catch (StockUnavailableException $exception) {
            $this->assertSame(100.0, $exception->issues[0]['available']);
        }
        $this->assertSame(0, IngredientReservation::where('order_id', $order->order_id)->count());
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->ledger->reserve($order->order_id, [['ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 1, 'unit' => 'portion']], null);
    }

    public function test_reservation_allocates_fefo_lots_and_release_and_consume_use_the_same_lots(): void
    {
        $this->ledger->receivePurchase($this->ingredient->ingredient_id, 1, 'kg', 30000, null, 'LOT-LATER', 'B-LATER', '2027-01-20');
        $this->ledger->receivePurchase($this->ingredient->ingredient_id, 1, 'kg', 25000, null, 'LOT-SOONER', 'B-SOON', '2026-12-20');
        $lots = IngredientStockLot::orderBy('expiry_date')->get();
        $order = $this->order('INV-LOT-1');

        $this->ledger->reserve($order->order_id, [['ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 1200, 'unit' => 'g']], null);
        $allocations = IngredientReservationAllocation::with('lot')->get()->keyBy('inventory_lot_id');
        $this->assertCount(2, $allocations);
        $this->assertSame('1000.000', $allocations[$lots[0]->inventory_lot_id]->quantity);
        $this->assertSame('200.000', $allocations[$lots[1]->inventory_lot_id]->quantity);
        $this->assertSame('25.000000', $allocations[$lots[0]->inventory_lot_id]->cost_per_stock_unit_snapshot);
        $this->assertSame('30.000000', $allocations[$lots[1]->inventory_lot_id]->cost_per_stock_unit_snapshot);
        try {
            $allocations[$lots[0]->inventory_lot_id]->update(['cost_per_stock_unit_snapshot' => 999]);
            $this->fail('Reservation cost snapshots must be immutable.');
        } catch (\LogicException) {
            $this->assertSame('25.000000', $allocations[$lots[0]->inventory_lot_id]->fresh()->cost_per_stock_unit_snapshot);
        }
        try {
            $lots[0]->update(['cost_per_stock_unit' => 999]);
            $this->fail('Receipt lot cost must be immutable.');
        } catch (\LogicException) {
            $this->assertSame('25.000000', $lots[0]->fresh()->cost_per_stock_unit);
        }

        $this->ledger->release($order->order_id, 'Customer cancelled before cooking', null);
        $this->assertSame(2, IngredientReservationAllocation::where('status', 'released')->count());
        $this->assertSame('1000.000', $lots[0]->fresh()->quantity_remaining);
        $this->assertSame('1000.000', $lots[1]->fresh()->quantity_remaining);

        $nextOrder = $this->order('INV-LOT-2');
        $this->ledger->reserve($nextOrder->order_id, [['ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 300, 'unit' => 'g']], null);
        $this->ledger->consume($nextOrder->order_id, null);
        $this->assertSame('700.000', $lots[0]->fresh()->quantity_remaining);
        $consumption = IngredientStockTransaction::where('order_id', $nextOrder->order_id)->where('transaction_type', 'consumption')->firstOrFail();
        $this->assertSame((int) $lots[0]->inventory_lot_id, (int) $consumption->inventory_lot_id);
        $this->assertSame('25.000000', $consumption->cost_per_stock_unit);
    }

    public function test_reservations_skip_expired_lots_and_expiry_issue_targets_expired_lot(): void
    {
        $expired = $this->ledger->receivePurchase($this->ingredient->ingredient_id, 1, 'kg', 10000, null, null, 'EXPIRED', today()->subDay()->toDateString());
        $fresh = $this->ledger->receivePurchase($this->ingredient->ingredient_id, 1, 'kg', 20000, null, null, 'FRESH', today()->addDay()->toDateString());
        $order = $this->order('INV-EXPIRY-1');
        $this->ledger->reserve($order->order_id, [['ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 100, 'unit' => 'g']], null);
        $allocation = IngredientReservationAllocation::where('reservation_id', IngredientReservation::where('order_id', $order->order_id)->value('reservation_id'))->firstOrFail();
        $this->assertSame((int) $fresh->inventory_lot_id, (int) $allocation->inventory_lot_id);
        $issue = $this->ledger->issue($this->ingredient->ingredient_id, 100, 'g', 'waste_expired', null);
        $this->assertSame('issue', $issue->transaction_type);
        $this->assertSame((int) $expired->inventory_lot_id, (int) $issue->inventory_lot_id);
        $this->assertSame('1000.000', $fresh->lot->fresh()->quantity_remaining);
    }

    public function test_reservation_for_future_cook_date_skips_lots_expiring_before_that_date(): void
    {
        $soon = $this->ledger->receivePurchase($this->ingredient->ingredient_id, 1, 'kg', 10000, null, null, 'SOON', today()->addDay()->toDateString());
        $later = $this->ledger->receivePurchase($this->ingredient->ingredient_id, 1, 'kg', 20000, null, null, 'LATER', today()->addDays(10)->toDateString());
        $order = $this->order('INV-FUTURE-EXPIRY');
        $this->ledger->reserve($order->order_id, [['ingredient_id' => $this->ingredient->ingredient_id, 'quantity' => 100, 'unit' => 'g']], null, today()->addDays(5)->toDateString());
        $allocation = IngredientReservationAllocation::where('reservation_id', IngredientReservation::where('order_id', $order->order_id)->value('reservation_id'))->firstOrFail();
        $this->assertSame((int) $later->inventory_lot_id, (int) $allocation->inventory_lot_id);
        $this->assertSame('1000.000', $soon->lot->fresh()->quantity_remaining);
    }

    public function test_unexpired_lots_are_issued_before_later_and_undated_stock(): void
    {
        $this->ledger->receivePurchase($this->ingredient->ingredient_id, 0.25, 'kg', 10000, null, null, 'EXPIRING', '2026-12-10');
        $this->ledger->receivePurchase($this->ingredient->ingredient_id, 0.5, 'kg', 15000, null, null, 'NO-DATE', null);

        $issue = $this->ledger->issue($this->ingredient->ingredient_id, 100, 'g', 'internal_use', null);

        $this->assertSame('LN-'.now()->format('Ymd').'-0001', $issue->lot->batch_code);
        $this->assertSame('150.000', $issue->lot->fresh()->quantity_remaining);
    }

    private function order(string $id): Order
    {
        $userId = User::firstOrCreate(['email' => 'stock-test@example.test'], ['username' => 'Stock test', 'role' => 'user'])->user_id;
        return Order::create(['order_id' => $id, 'user_id' => $userId, 'order_type' => 'delivery', 'subtotal_price' => 1000]);
    }

    private function orderItem(string $orderId, string $name): OrderItem
    {
        static $index = 0;
        $index++;
        $typeId = \Illuminate\Support\Facades\DB::table('dish_types')->insertGetId(['type_name' => 'Cost test ' . $index], 'type_id');
        $dish = Dish::create(['type_id' => $typeId, 'dish_name' => $name, 'dish_name_en' => $name,
            'price' => 1000, 'image_url' => '00.jpg', 'is_active' => false]);
        return OrderItem::create(['order_id' => $orderId, 'dish_id' => $dish->dish_id, 'quantity' => 1,
            'unit_price' => 1000, 'price_tier' => 'standard']);
    }
}
