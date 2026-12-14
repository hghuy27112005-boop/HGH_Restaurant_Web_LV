<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\IngredientStockLot;
use App\Models\IngredientStockTransaction;
use App\Models\StockDocument;
use App\Models\User;
use App\Services\GeminiChatbotService;
use App\Services\InventoryLedgerService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockDocumentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(GeminiChatbotService::class, function ($mock) {
            $mock->shouldReceive('reviewInventoryIngredientName')->andReturnUsing(function ($name) {
                $names = ['gạo mới' => 'New rice', 'xá xíu' => 'Char siu', 'tên khác' => 'Char siu', 'nguyên liệu khác' => 'Different ingredient'];

                return ['valid' => true, 'name_en' => $names[mb_strtolower($name)] ?? 'Test ingredient '.substr(hash('sha256', $name), 0, 8), 'reason_vi' => '', 'reason_en' => ''];
            });
        });
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    private function ingredient(): Ingredient
    {
        return Ingredient::create(['ingredient_key' => 'TEST-'.Str::random(8), 'ingredient_name' => 'Rice', 'ingredient_name_vi' => 'Gạo', 'stock_kind' => 'solid', 'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => '1000', 'preparation_basis' => 'input_weight']);
    }

    private function receipt(Ingredient $ingredient, array $extra = []): array
    {
        return array_replace_recursive(['kind' => 'receipt', 'request_key' => (string) Str::uuid(), 'confirm' => true, 'items' => [['ingredient_id' => $ingredient->ingredient_id, 'quantity' => '1.125', 'unit_price' => '12345.67', 'expiry_date' => today()->addDays(10)->toDateString()]]], $extra);
    }

    public function test_receipt_is_atomic_idempotent_and_has_fixed_snapshot_and_pdf(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $payload = $this->receipt($ingredient);
        $result = $this->postJson('/api/admin/stocks/documents', $payload)->assertCreated();
        $id = $result->json('data.id');
        $this->postJson('/api/admin/stocks/documents', $payload)->assertCreated();
        $this->assertSame(1, StockDocument::count());
        $this->assertSame('1125.000', IngredientStock::first()->quantity_left);
        $this->assertSame('13888.88', StockDocument::first()->total);
        $ingredient->update(['ingredient_name_vi' => 'Tên mới']);
        $this->assertSame('Gạo', StockDocument::first()->items->first()->name_vi);
        $response = $this->get('/api/admin/stocks/documents/'.$id.'/pdf')->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
        if (! is_dir(base_path('../tmp/pdfs'))) {
            mkdir(base_path('../tmp/pdfs'), 0777, true);
        }
        file_put_contents(base_path('../tmp/pdfs/stock-receipt-test.pdf'), $response->getContent());
    }

    public function test_expiry_is_required_and_document_quantity_can_differ_without_a_note(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['expiry_date' => null]]]))->assertUnprocessable();
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['document_quantity' => '2']]]))->assertCreated();
        $this->assertSame(1, IngredientStockTransaction::count());
    }

    public function test_bad_second_line_rolls_back_entire_receipt(): void
    {
        $this->admin();
        $a = $this->ingredient();
        $b = $this->ingredient();
        $payload = $this->receipt($a);
        $payload['items'][] = ['ingredient_id' => $b->ingredient_id, 'quantity' => '1', 'unit_price' => '20', 'expiry_date' => null];
        $this->postJson('/api/admin/stocks/documents', $payload)->assertUnprocessable();
        $this->assertSame(0, StockDocument::count());
        $this->assertSame(0, IngredientStockTransaction::count());
    }

    public function test_draft_does_not_move_stock_and_confirmation_is_idempotent(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $id = $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['confirm' => false]))->assertCreated()->json('data.id');
        $this->assertSame(0, IngredientStockTransaction::count());
        $this->getJson('/api/admin/stocks/documents')->assertOk()->assertJsonPath('data.0.draft_items.0.quantity', '1.125')->assertJsonPath('data.0.draft_items.0.quantity_basis', 'purchase');
        $this->postJson('/api/admin/stocks/documents/'.$id.'/transition', ['action' => 'confirm'])->assertOk();
        $this->postJson('/api/admin/stocks/documents/'.$id.'/transition', ['action' => 'confirm'])->assertOk();
        $this->assertSame(1, IngredientStockTransaction::count());
        $this->postJson('/api/admin/stocks/documents/'.$id.'/transition', ['action' => 'cancel'])->assertConflict();
    }

    public function test_issue_spans_lots_and_keeps_each_lot_price(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['quantity' => '1', 'unit_price' => '100000']]]))->assertCreated();
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['quantity' => '2', 'unit_price' => '120000', 'expiry_date' => today()->addDays(20)->toDateString()]]]))->assertCreated();
        $result = $this->postJson('/api/admin/stocks/documents', ['kind' => 'issue', 'request_key' => (string) Str::uuid(), 'confirm' => true, 'reason' => 'internal_use', 'items' => [['ingredient_id' => $ingredient->ingredient_id, 'quantity' => '1300']]])->assertCreated();
        $this->assertCount(2, $result->json('data.items'));
        $this->assertSame('136000.00', $result->json('data.total'));
        $details = $this->getJson('/api/admin/stocks/ingredients/'.$ingredient->ingredient_id.'/details')->assertOk();
        $details->assertJsonPath('receipts.total', 2)->assertJsonPath('issues.total', 2)
            ->assertJsonPath('receipts.data.0.unit', 'kg')
            ->assertJsonPath('receipts.data.0.quantity', '2.000000000')
            ->assertJsonPath('receipts.data.0.amount', '240000.00')
            ->assertJsonPath('issues.data.0.unit', 'g')
            ->assertJsonPath('issues.data.0.quantity', '300.000000000')
            ->assertJsonPath('issues.data.0.amount', '36000.00');
        $other = $this->ingredient();
        $this->getJson('/api/admin/stocks/ingredients/'.$other->ingredient_id.'/details')->assertOk()->assertJsonPath('receipts.total', 0)->assertJsonPath('issues.total', 0);
        $response = $this->get('/api/admin/stocks/documents/'.$result->json('data.id').'/pdf')->assertOk();
        file_put_contents(base_path('../tmp/pdfs/stock-issue-test.pdf'), $response->getContent());
        $this->getJson('/api/admin/stocks/reports')->assertOk()->assertJsonPath('data.0.reconciled', true)->assertJsonPath('data.0.closing', '1700.000');
    }

    public function test_catalog_cannot_change_identity_or_discontinue_stock(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient))->assertCreated();
        $this->patchJson('/api/admin/stocks/catalog/'.$ingredient->ingredient_id.'/status', ['is_discontinued' => true])->assertConflict();
        $this->postJson('/api/admin/stocks/transactions/'.IngredientStockTransaction::first()->getKey().'/reverse', ['reason' => 'test'])->assertUnprocessable();
    }

    public function test_customer_cannot_manage_documents(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user']));
        $this->getJson('/api/admin/stocks/documents')->assertForbidden();
        $this->getJson('/api/admin/stocks/ingredients/'.$this->ingredient()->ingredient_id.'/details')->assertForbidden();
    }

    public function test_document_list_returns_existing_receipts_and_recovers_after_empty_search(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $receipt = $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient))->assertCreated()->json('data');
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient))->assertCreated();
        $this->getJson('/api/admin/stocks/documents?search=DOES-NOT-EXIST')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/stocks/documents?search=')->assertOk()->assertJsonPath('total', 2)->assertJsonCount(2, 'data')->assertJsonPath('last_page', 1);
        foreach ([$receipt['code'], $receipt['items'][0]['batch_code'], $ingredient->ingredient_code, 'Gạo', 'Rice'] as $search) {
            $result = $this->getJson('/api/admin/stocks/documents?'.http_build_query(['search' => $search]))->assertOk();
            $this->assertContains($receipt['code'], array_column($result->json('data'), 'code'));
        }
    }

    public function test_structured_document_search_is_scoped_to_type_date_and_sequence_and_rejects_regex_input(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Ho_Chi_Minh'));
        $a = $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient))->assertCreated()->json('data');
        $issue = $this->postJson('/api/admin/stocks/documents', ['kind' => 'issue', 'request_key' => (string) Str::uuid(), 'confirm' => true, 'reason' => 'internal_use', 'items' => [['ingredient_id' => $ingredient->ingredient_id, 'quantity' => '1']]])->assertCreated()->json('data');
        $this->travel(1)->days();
        $b = $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient))->assertCreated()->json('data');
        $url = '/api/admin/stocks/documents?';
        $this->getJson($url.http_build_query(['kind' => 'receipt']))->assertOk()->assertJsonPath('total', 2);
        $this->getJson($url.http_build_query(['kind' => 'receipt', 'code_date' => '20261208']))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', $a['code']);
        $sequence = substr($issue['code'], strrpos($issue['code'], '-') + 1);
        $this->getJson($url.http_build_query(['kind' => 'issue', 'code_sequence' => ltrim($sequence, '0')]))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', $issue['code']);
        $this->getJson($url.http_build_query(['kind' => 'receipt', 'code_sequence' => $sequence]))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.http_build_query(['kind' => 'receipt', 'code_date' => '2026120']))->assertOk()->assertJsonPath('total', 2);
        $this->getJson($url.http_build_query(['kind' => 'receipt', 'code_date' => '20261209', 'code_sequence' => substr($b['code'], strrpos($b['code'], '-') + 1), 'suggest' => 1]))->assertOk()->assertJsonPath('codes.0', $b['code'])->assertJsonCount(1, 'codes');
        foreach ([['kind' => 'issue', 'code_date' => '.*'], ['kind' => 'receipt', 'code_sequence' => '1|2'], ['kind' => 'other'], ['code_date' => '20261208'], ['kind' => 'receipt', 'code_date' => '202612081']] as $bad) {
            $this->getJson($url.http_build_query($bad))->assertUnprocessable();
        }
        foreach (['0013', '0136'] as $number) {
            StockDocument::create(['code' => 'PX-20261209-'.$number, 'kind' => 'issue', 'request_key' => (string) Str::uuid(), 'status' => 'draft', 'document_date' => now(), 'total' => '0', 'cost_complete' => true]);
        }
        $this->getJson($url.http_build_query(['kind' => 'issue', 'code_date' => '20261209', 'code_sequence' => '13']))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'PX-20261209-0013');
        $this->getJson($url.http_build_query(['kind' => 'issue', 'code_date' => '20261209', 'code_sequence' => '13', 'suggest' => 1]))->assertOk()->assertJsonCount(2, 'codes');
        $this->travelBack();
    }

    public function test_old_issue_display_uses_purchase_unit_and_vietnam_time_without_rewriting_original(): void
    {
        $this->admin();
        $this->travelTo(Carbon::parse('2026-12-08 14:20:29', 'Asia/Ho_Chi_Minh'));
        $ingredient = $this->ingredient();
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['quantity' => '7', 'unit_price' => '249000']]]))->assertCreated();
        $issue = $this->postJson('/api/admin/stocks/documents', ['kind' => 'issue', 'request_key' => (string) Str::uuid(), 'confirm' => true, 'reason' => 'internal_use', 'items' => [['ingredient_id' => $ingredient->ingredient_id, 'quantity' => '7000']]])->assertCreated()->json('data');
        $this->getJson('/api/admin/stocks/documents?'.http_build_query(['search' => $issue['code']]))->assertOk()
            ->assertJsonPath('data.0.document_date_display', '08/12/2026 14:20:29')
            ->assertJsonPath('data.0.display_items.0.unit', 'kg')->assertJsonPath('data.0.display_items.0.actual_quantity', '7.000000000')
            ->assertJsonPath('data.0.display_items.0.unit_price', '249000.000000')->assertJsonPath('data.0.display_items.0.amount', '1743000.00')
            ->assertJsonPath('data.0.items.0.unit', 'g')->assertJsonPath('data.0.items.0.actual_quantity', '7000.000000000');
        $this->get('/api/admin/stocks/documents/'.$issue['id'].'/pdf')->assertOk();
        $this->assertSame('g', StockDocument::find($issue['id'])->items->first()->unit);
        $this->assertSame('0.000', IngredientStock::first()->quantity_left);
        $this->travelBack();
    }

    public function test_stock_unit_receipt_and_issue_use_the_same_unit_and_cost(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $result = $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['quantity' => '3000', 'unit_price' => '100', 'quantity_basis' => 'stock']]]))
            ->assertCreated()->assertJsonPath('data.items.0.unit', 'g')->assertJsonPath('data.items.0.actual_quantity', '3000.000000000')->assertJsonPath('data.total', '300000.00');
        $code = $result->json('data.items.0.batch_code');
        $this->assertSame('3000.000', IngredientStock::first()->quantity_left);
        $this->postJson('/api/admin/stocks/documents/preview', ['reason' => 'internal_use', 'items' => [['ingredient_id' => $ingredient->ingredient_id, 'quantity' => '3000']]])
            ->assertOk()->assertJsonPath('items.0.shortage', '0.000')->assertJsonPath('items.0.allocations.0.batch_code', $code)->assertJsonPath('total', '300000.00');
        $this->postJson('/api/admin/stocks/documents', ['kind' => 'issue', 'request_key' => (string) Str::uuid(), 'confirm' => true, 'reason' => 'internal_use', 'items' => [['ingredient_id' => $ingredient->ingredient_id, 'quantity' => '3000']]])
            ->assertCreated()->assertJsonPath('data.items.0.unit', 'g')->assertJsonPath('data.items.0.unit_price', '100.000000')->assertJsonPath('data.total', '300000.00');
    }

    public function test_receipt_code_preview_does_not_create_lots_or_consume_the_daily_sequence(): void
    {
        $this->admin();
        $code = $this->getJson('/api/admin/stocks/documents/lot-codes')->assertOk()->json('codes.0');
        $this->getJson('/api/admin/stocks/documents/lot-codes')->assertOk()->assertJsonPath('codes.0', $code);
        $this->assertSame(0, IngredientStockLot::count());
        $this->postJson('/api/admin/stocks/documents', $this->receipt($this->ingredient()))->assertCreated()->assertJsonPath('data.items.0.batch_code', $code);
    }

    public function test_manual_purchase_unit_issue_converts_stock_and_keeps_each_lot_price(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        foreach ([['1', '100000'], ['2', '120000']] as [$quantity, $price]) {
            $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['quantity' => $quantity, 'unit_price' => $price, 'quantity_basis' => 'purchase']]]))->assertCreated()->assertJsonPath('data.items.0.unit', 'kg');
        }
        $items = [['ingredient_id' => $ingredient->ingredient_id, 'quantity' => '1.3', 'quantity_basis' => 'purchase']];
        $this->postJson('/api/admin/stocks/documents/preview', ['reason' => 'internal_use', 'items' => $items])->assertOk()
            ->assertJsonPath('items.0.unit', 'kg')->assertJsonPath('items.0.allocations.0.quantity', '1.000000000')
            ->assertJsonPath('items.0.allocations.1.quantity', '0.300000000')
            ->assertJsonPath('items.0.allocations.1.unit_price', '120000.000000')->assertJsonPath('total', '136000.00');
        $this->postJson('/api/admin/stocks/documents', ['kind' => 'issue', 'request_key' => (string) Str::uuid(), 'confirm' => true, 'reason' => 'internal_use', 'items' => $items])->assertCreated()
            ->assertJsonPath('data.items.0.unit', 'kg')->assertJsonPath('data.items.0.actual_quantity', '1.000000000')
            ->assertJsonPath('data.items.1.actual_quantity', '0.300000000')->assertJsonPath('data.items.1.stock_quantity', '300.000')
            ->assertJsonPath('data.items.1.unit_price', '120000.000000')->assertJsonPath('data.total', '136000.00');
        $this->assertSame('1700.000', IngredientStock::first()->quantity_left);
    }

    public function test_receipts_accept_point_two_and_two_half_kg_lines_with_fractional_document_quantities(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['quantity' => '0.2', 'document_quantity' => '0.2', 'unit_price' => '100000', 'quantity_basis' => 'purchase']]]))
            ->assertCreated()->assertJsonPath('data.items.0.actual_quantity', '0.200000000')->assertJsonPath('data.items.0.document_quantity', '0.200000000')->assertJsonPath('data.total', '20000.00');
        $payload = $this->receipt($ingredient, ['items' => [['quantity' => '0.5', 'document_quantity' => '0.5', 'unit_price' => '100000', 'quantity_basis' => 'purchase']]]);
        $payload['items'][] = array_replace($payload['items'][0], ['document_quantity' => null, 'unit_price' => '120000']);
        $this->postJson('/api/admin/stocks/documents', $payload)->assertCreated()->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.actual_quantity', '0.500000000')->assertJsonPath('data.items.1.actual_quantity', '0.500000000')->assertJsonPath('data.items.1.document_quantity', null)->assertJsonPath('data.total', '110000.00');
        $this->assertSame('1200.000', IngredientStock::first()->quantity_left);
        $this->assertSame(3, IngredientStockLot::count());
    }

    public function test_purchase_issue_keeps_subgram_lot_splits_without_rounding_purchase_quantity(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        foreach ([['0.0005', '100000'], ['0.0005', '120000']] as [$quantity, $price]) {
            $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['quantity' => $quantity, 'unit_price' => $price, 'quantity_basis' => 'purchase']]]))->assertCreated();
        }
        $this->postJson('/api/admin/stocks/documents', ['kind' => 'issue', 'request_key' => (string) Str::uuid(), 'confirm' => true, 'reason' => 'internal_use', 'items' => [['ingredient_id' => $ingredient->ingredient_id, 'quantity' => '0.001', 'quantity_basis' => 'purchase']]])
            ->assertCreated()->assertJsonPath('data.items.0.actual_quantity', '0.000500000')->assertJsonPath('data.items.1.actual_quantity', '0.000500000')->assertJsonPath('data.total', '110.00');
        $this->assertSame('0.000', IngredientStock::first()->quantity_left);
    }

    public function test_bottle_receipts_and_manual_issues_convert_to_ml(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $ingredient->update(['stock_kind' => 'liquid', 'quantity_unit' => 'ml', 'purchase_unit' => 'bottle', 'purchase_to_stock_factor' => '650']);
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['quantity' => '2', 'unit_price' => '32500', 'quantity_basis' => 'purchase']]]))->assertCreated()->assertJsonPath('data.items.0.unit', 'bottle');
        $this->assertSame('1300.000', IngredientStock::first()->quantity_left);
        $this->postJson('/api/admin/stocks/documents', ['kind' => 'issue', 'request_key' => (string) Str::uuid(), 'confirm' => true, 'reason' => 'internal_use', 'items' => [['ingredient_id' => $ingredient->ingredient_id, 'quantity' => '0.5', 'quantity_basis' => 'purchase']]])
            ->assertCreated()->assertJsonPath('data.items.0.unit', 'bottle')->assertJsonPath('data.items.0.actual_quantity', '0.500000000')->assertJsonPath('data.items.0.stock_quantity', '325.000')->assertJsonPath('data.items.0.unit_price', '32500.000000')->assertJsonPath('data.total', '16250.00');
        $this->assertSame('975.000', IngredientStock::first()->quantity_left);
    }

    public function test_old_stock_unit_draft_is_displayed_in_purchase_units_without_changing_stored_draft(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $id = $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['confirm' => false, 'items' => [['quantity' => '0.5', 'unit_price' => '100', 'quantity_basis' => 'stock']]]))->assertCreated()->json('data.id');
        $this->getJson('/api/admin/stocks/documents')->assertOk()->assertJsonPath('data.0.draft_items.0.quantity', '0.000500000')->assertJsonPath('data.0.draft_items.0.unit_price', '100000.000000')->assertJsonPath('data.0.draft_items.0.quantity_basis', 'purchase');
        $this->assertSame('stock', StockDocument::find($id)->draft_items[0]['quantity_basis']);
        $this->assertSame(0, IngredientStockTransaction::count());
    }

    public function test_lot_code_counts_daily_imports_and_retains_consumed_lots(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $this->travelTo(now()->startOfDay()->addHours(10));
        $prefix = 'LN-'.now()->format('Ymd').'-';
        foreach (['0001', '0002'] as $suffix) {
            $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient))
                ->assertCreated()->assertJsonPath('data.items.0.batch_code', $prefix.$suffix)
                ->assertJsonPath('data.items.0.ingredient_code', $ingredient->ingredient_code);
        }
        $this->postJson('/api/admin/stocks/documents', ['kind' => 'issue', 'request_key' => (string) Str::uuid(), 'confirm' => true, 'reason' => 'internal_use', 'items' => [['ingredient_id' => $ingredient->ingredient_id, 'quantity' => '2250']]])->assertCreated();
        $this->assertSame(2, IngredientStockLot::count());
        $this->assertSame('0.000', IngredientStockLot::first()->quantity_remaining);
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient))->assertCreated()->assertJsonPath('data.items.0.batch_code', $prefix.'0003');
        $this->travel(1)->days();
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient))->assertCreated()->assertJsonPath('data.items.0.batch_code', 'LN-'.now()->format('Ymd').'-0001');
        $this->travelBack();
    }

    public function test_manual_lot_code_is_rejected_without_stock_changes(): void
    {
        $this->admin();
        $this->postJson('/api/admin/stocks/documents', $this->receipt($this->ingredient(), ['items' => [['batch_code' => 'LN-FAKE']]]))->assertUnprocessable();
        $this->assertSame(0, IngredientStockTransaction::count());
    }

    public function test_issue_preview_is_read_only_and_does_not_allocate_the_same_stock_twice(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['quantity' => '1', 'unit_price' => '100000']]]))->assertCreated();
        $this->postJson('/api/admin/stocks/documents/preview', ['reason' => 'internal_use', 'items' => [
            ['ingredient_id' => $ingredient->ingredient_id, 'quantity' => '600'],
            ['ingredient_id' => $ingredient->ingredient_id, 'quantity' => '600'],
        ]])->assertOk()->assertJsonPath('items.0.shortage', '0.000')->assertJsonPath('items.1.shortage', '200.000');
        $this->assertSame('1000.000', IngredientStock::first()->quantity_left);
        $this->assertSame(1, IngredientStockTransaction::count());
        $this->assertSame(1, StockDocument::count());
    }

    public function test_catalog_codes_are_automatic_and_fixed_options_are_validated(): void
    {
        $this->admin();
        $payload = ['ingredient_name' => 'new rice', 'ingredient_name_vi' => 'gạo mới', 'ingredient_group' => 'starch', 'stock_kind' => 'solid', 'quantity_unit' => 'g', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => '999', 'ingredient_price' => '65000', 'preparation_basis' => 'input_weight', 'minimum_stock' => '0', 'expiry_warning_days' => 30];
        $response = $this->postJson('/api/admin/stocks/catalog', $payload)->assertCreated()
            ->assertJsonPath('data.ingredient_name_vi', 'Gạo mới')->assertJsonPath('data.ingredient_name', 'New rice')
            ->assertJsonPath('data.purchase_to_stock_factor', '1000.0000');
        $this->assertMatchesRegularExpression('/^NL-\d{6,}$/', $response->json('data.ingredient_code'));
        foreach ([['ingredient_code' => 'FAKE'], ['ingredient_group' => 'invented'], ['purchase_unit' => 'invented'], ['expiry_warning_days' => 0]] as $invalid) {
            $this->postJson('/api/admin/stocks/catalog', array_replace($payload, $invalid))->assertUnprocessable();
        }
    }

    public function test_catalog_rejects_duplicate_names_on_create_and_rename(): void
    {
        $this->admin();
        $payload = ['ingredient_name' => 'Char siu', 'ingredient_name_vi' => 'Xá xíu', 'ingredient_group' => 'protein', 'stock_kind' => 'solid', 'quantity_unit' => 'g', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => '1000', 'ingredient_price' => '65000', 'preparation_basis' => 'input_weight', 'minimum_stock' => '0', 'expiry_warning_days' => 30];
        $first = $this->postJson('/api/admin/stocks/catalog', $payload)->assertCreated()->json('data.ingredient_id');
        $this->postJson('/api/admin/stocks/catalog', array_replace($payload, ['ingredient_name' => 'Different English', 'ingredient_name_vi' => '  xÁ   XÍU  ']))->assertUnprocessable()->assertJsonValidationErrors('ingredient_name_vi');
        $this->postJson('/api/admin/stocks/catalog', array_replace($payload, ['ingredient_name' => ' CHAR   SIU ', 'ingredient_name_vi' => 'Tên khác']))->assertUnprocessable()->assertJsonValidationErrors('ingredient_name');
        $this->putJson('/api/admin/stocks/catalog/'.$first, $payload)->assertOk();
        $other = array_replace($payload, ['ingredient_name' => 'Different ingredient', 'ingredient_name_vi' => 'Nguyên liệu khác']);
        $second = $this->postJson('/api/admin/stocks/catalog', $other)->assertCreated()->json('data.ingredient_id');
        $this->putJson('/api/admin/stocks/catalog/'.$second, array_replace($other, ['ingredient_name_vi' => 'Xá xíu']))->assertUnprocessable()->assertJsonValidationErrors('ingredient_name_vi');
        $this->assertSame('Nguyên liệu khác', Ingredient::find($second)->ingredient_name_vi);
        $this->assertSame(2, Ingredient::count());
    }

    public function test_unused_ingredient_can_be_discontinued_and_stock_is_a_specific_blocker(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $url = '/api/admin/stocks/catalog/'.$ingredient->ingredient_id.'/status';
        $this->patchJson($url, ['is_discontinued' => true])->assertOk()->assertJsonPath('data.is_discontinued', true);
        $this->patchJson($url, ['is_discontinued' => false])->assertOk();
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient))->assertCreated();
        $blocked = $this->withHeader('Accept-Language', 'vi')->patchJson($url, ['is_discontinued' => true])->assertConflict()->assertJsonPath('details.stock', true)->assertJsonPath('details.reservations', false);
        $this->assertStringContainsString('1125.000 g', $blocked->json('message'));
        $this->assertStringNotContainsString('món đang bán', $blocked->json('message'));
        app(InventoryLedgerService::class)->issue($ingredient->ingredient_id, '1125', 'g', 'internal_use', null);
        $this->patchJson($url, ['is_discontinued' => true])->assertOk()->assertJsonPath('data.is_discontinued', true);
        $this->assertSame(1, IngredientStockLot::count());
    }

    public function test_purchase_conversion_change_does_not_rewrite_old_lot(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['quantity' => '1']]]))->assertCreated();
        $ingredient->update(['purchase_to_stock_factor' => '500']);
        $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient, ['items' => [['quantity' => '1']]]))->assertCreated();
        $lots = IngredientStockLot::orderBy('inventory_lot_id')->get();
        $this->assertSame('1000.000', $lots[0]->quantity_received);
        $this->assertSame('500.000', $lots[1]->quantity_received);
        $this->assertSame('1000.0000', $lots[0]->purchase_to_stock_factor);
        $this->assertSame('1500.000', IngredientStock::first()->quantity_left);
    }

    public function test_correction_is_linked_and_cannot_be_repeated(): void
    {
        $this->admin();
        $ingredient = $this->ingredient();
        $id = $this->postJson('/api/admin/stocks/documents', $this->receipt($ingredient))->assertCreated()->json('data.id');
        $this->postJson('/api/admin/stocks/documents/'.$id.'/transition', ['action' => 'reverse', 'reason' => 'Nhập nhầm'])->assertOk()->assertJsonPath('data.reverses_document_id', $id);
        $this->assertSame('0.000', IngredientStock::first()->quantity_left);
        $this->assertSame('confirmed', StockDocument::find($id)->status);
        $this->postJson('/api/admin/stocks/documents/'.$id.'/transition', ['action' => 'reverse', 'reason' => 'Lặp lại'])->assertUnprocessable();
    }
}
