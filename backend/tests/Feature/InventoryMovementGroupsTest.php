<?php

namespace Tests\Feature;

use App\Models\{Ingredient, IngredientStockTransaction, Order, OrderItem, Dish, StockDocument, User};
use App\Services\{InventoryLedgerService, StockDocumentService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryMovementGroupsTest extends TestCase
{
    use RefreshDatabase;

    private function ingredient(): Ingredient
    {
        return Ingredient::create(['ingredient_key' => 'group-rice', 'ingredient_name' => 'Rice', 'ingredient_name_vi' => 'Gạo', 'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000, 'preparation_basis' => 'input_weight']);
    }

    public function test_document_groups_are_paginated_before_their_complete_lines_are_loaded(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $ingredient = $this->ingredient();
        $documents = app(StockDocumentService::class);
        $ledger = app(InventoryLedgerService::class);
        $document = $documents->create('receipt', null);
        for ($i = 0; $i < 51; $i++) {
            $documents->within($document, [], fn () => $ledger->receivePurchase($ingredient->ingredient_id, 1, 'kg', 1000, null));
        }
        $documents->confirm($document);
        for ($i = 0; $i < 25; $i++) $ledger->receivePurchase($ingredient->ingredient_id, 1, 'kg', 1000, null);
        $url = '/api/admin/stocks/ingredients/history?grouped=1';
        $this->getJson($url)->assertOk()->assertJsonPath('total', 26)->assertJsonPath('last_page', 2)->assertJsonCount(25, 'data');
        $response = $this->getJson($url.'&page=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(51, 'data.0.lines')->assertJsonPath('data.0.document_code', $document->code)->assertJsonPath('data.0.ingredient_count', 1);
        $this->assertCount(51, array_unique(array_column($response->json('data.0.lines'), 'transaction_id')));
        $this->getJson($url.'&dates=31%2F02%2F2026')->assertUnprocessable();
    }

    public function test_cooking_group_preserves_dish_and_lot_attribution_from_recorded_movements(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = $this->ingredient();
        $ledger = app(InventoryLedgerService::class);
        $ledger->receivePurchase($ingredient->ingredient_id, '.1', 'kg', 10000, null);
        $ledger->receivePurchase($ingredient->ingredient_id, '1', 'kg', 20000, null);
        $order = Order::create(['order_id' => 'GROUP-COOK', 'user_id' => $user->user_id, 'order_type' => 'delivery', 'subtotal_price' => 2000]);
        $type = DB::table('dish_types')->insertGetId(['type_name' => 'History dishes'], 'type_id');
        $requirements = [];
        foreach (['Cơm gà', 'Cơm bò'] as $name) {
            $dish = Dish::create(['type_id' => $type, 'dish_name' => $name, 'dish_name_en' => 'Rice dish', 'price' => 1000, 'image_url' => '00.jpg']);
            $item = OrderItem::create(['order_id' => $order->order_id, 'dish_id' => $dish->dish_id, 'quantity' => 2, 'unit_price' => 1000]);
            $requirements[] = ['ingredient_id' => $ingredient->ingredient_id, 'quantity' => 150, 'unit' => 'g', 'order_item_id' => $item->order_item_id];
        }
        $ledger->reserve($order->order_id, $requirements);
        $ledger->consume($order->order_id);
        // Later edits to recipes/snapshots must not change historical quantities.
        $order->items()->update(['ingredient_quantities_snapshot' => json_encode([])]);
        $response = $this->getJson('/api/admin/stocks/ingredients/history?grouped=1')->assertOk();
        $group = collect($response->json('data'))->firstWhere('type', 'consumption');
        $this->assertSame('GROUP-COOK', $group['order_id']);
        $this->assertCount(2, $group['dishes']);
        $this->assertCount(3, $group['lines']);
        $this->assertCount(0, $group['unattributed_lines']);
        foreach ($group['dishes'] as $dish) {
            $this->assertEquals(150, array_sum(array_column($dish['lines'], 'quantity')));
            $this->assertSame(2, $dish['quantity']);
        }
        $this->assertCount(2, array_unique(array_column($group['lines'], 'batch_code')));
    }

    public function test_reversal_groups_all_document_lines_and_links_the_original_document(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $ingredient = $this->ingredient();
        $documents = app(StockDocumentService::class);
        $ledger = app(InventoryLedgerService::class);
        $document = $documents->create('receipt', null);
        for ($i = 0; $i < 2; $i++) $documents->within($document, [], fn () => $ledger->receivePurchase($ingredient->ingredient_id, 1, 'kg', 1000, null));
        $documents->confirm($document);
        $this->postJson('/api/admin/stocks/documents/'.$document->id.'/transition', ['action' => 'reverse', 'reason' => 'Correction test'])->assertOk();
        $response = $this->getJson('/api/admin/stocks/ingredients/history?grouped=1')->assertOk()->assertJsonPath('total', 2);
        $group = collect($response->json('data'))->firstWhere('type', 'reversal');
        $this->assertCount(2, $group['lines']);
        $this->assertSame($document->code, $group['original_document_code']);
        $this->assertNotSame($document->code, $group['document_code']);
        $this->assertSame(['decrease'], array_values(array_unique(array_column($group['lines'], 'direction'))));
    }

    public function test_reconciliation_without_lot_or_document_remains_a_separate_group(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $ingredient = $this->ingredient();
        $ledger = app(InventoryLedgerService::class);
        $entry = $ledger->receivePurchase($ingredient->ingredient_id, 1, 'kg', 1000, null);
        DB::table('ingredient_stocks')->where('ingredient_stock_id', $entry->ingredient_stock_id)->update(['quantity_left' => 900]);
        $ledger->adjustToCount($ingredient->ingredient_id, 950, 'g', 'Count test', null);
        $response = $this->getJson('/api/admin/stocks/ingredients/history?grouped=1')->assertOk()->assertJsonPath('total', 3);
        $group = collect($response->json('data'))->firstWhere('type', 'inventory_reconciliation');
        $this->assertNull($group['document_code']);
        $this->assertNull($group['lines'][0]['batch_code']);
        $this->assertSame('increase', $group['lines'][0]['direction']);
        $this->assertSame('100.000', $group['lines'][0]['quantity']);
    }
}
