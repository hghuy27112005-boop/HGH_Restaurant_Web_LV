<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InventoryIngredientNameTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini.api_key_admin' => 'test-key', 'services.gemini.api_key_user' => 'test-key']);
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    private function ai(array $answer): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($answer, JSON_UNESCAPED_UNICODE)]]]]]])]);
    }

    private function payload(string $name): array
    {
        return ['ingredient_name_vi' => $name, 'ingredient_name' => 'Forged English name', 'ingredient_group' => 'other', 'stock_kind' => 'solid', 'quantity_unit' => 'g', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => '1000', 'ingredient_price' => '65000', 'preparation_basis' => 'input_weight', 'minimum_stock' => '0', 'expiry_warning_days' => 30];
    }

    public function test_review_and_save_generate_english_server_side_and_reuse_the_checked_name(): void
    {
        $this->ai(['valid' => true, 'name_en' => 'Rice', 'reason_vi' => '', 'reason_en' => '']);
        $this->postJson('/api/admin/stocks/catalog/review-name', ['ingredient_name_vi' => 'gạo'])->assertOk()->assertJsonPath('valid', true)->assertJsonPath('name_en', 'Rice');
        $created = $this->postJson('/api/admin/stocks/catalog', $this->payload('gạo'))->assertCreated()->assertJsonPath('data.ingredient_name', 'Rice');
        Http::assertSentCount(1);
        $this->assertSame('Rice', Ingredient::find($created->json('data.ingredient_id'))->ingredient_name);
    }

    public function test_catalog_price_is_converted_from_purchase_units_and_lot_receipts_do_not_overwrite_it(): void
    {
        $this->ai(['valid'=>true,'name_en'=>'Rice','reason_vi'=>'','reason_en'=>'']);
        $payload = $this->payload('Gạo');
        $created = $this->postJson('/api/admin/stocks/catalog',$payload)->assertCreated()->assertJsonPath('data.cost_per_unit','65.0000')->assertJsonPath('data.ingredient_price','65000.0000');
        $id = $created->json('data.ingredient_id');
        $this->getJson('/api/admin/stocks/ingredients/by-date')->assertOk()->assertJsonPath('data.0.ingredient_price','65000.0000');
        $ledger = app(\App\Services\InventoryLedgerService::class);
        $ledger->receivePurchase($id,1,'kg',130000,null);
        $this->assertSame('65.0000',Ingredient::findOrFail($id)->cost_per_unit);
        $this->putJson('/api/admin/stocks/catalog/'.$id,[...$payload,'ingredient_price'=>'70000'])->assertOk()->assertJsonPath('data.cost_per_unit','70.0000');
        $lot = \App\Models\IngredientStockLot::firstOrFail();
        $this->assertEquals(130,$lot->cost_per_stock_unit);
        $this->assertEquals(1000,$lot->quantity_remaining);
        foreach ([null,0,-1,'abc'] as $invalid) $this->putJson('/api/admin/stocks/catalog/'.$id,[...$payload,'ingredient_price'=>$invalid])->assertUnprocessable()->assertJsonValidationErrors('ingredient_price');
    }

    public function test_package_price_uses_its_configured_conversion_and_cannot_be_forged(): void
    {
        $this->ai(['valid'=>true,'name_en'=>'Rice','reason_vi'=>'','reason_en'=>'']);
        $payload = [...$this->payload('Gạo'),'purchase_unit'=>'bag','purchase_to_stock_factor'=>'500','ingredient_price'=>'32500'];
        $this->postJson('/api/admin/stocks/catalog',[...$payload,'cost_per_unit'=>1])->assertUnprocessable()->assertJsonValidationErrors('cost_per_unit');
        $this->postJson('/api/admin/stocks/catalog',$payload)->assertCreated()->assertJsonPath('data.cost_per_unit','65.0000');
    }

    public function test_version_labels_are_rejected_even_when_client_supplies_a_valid_english_name(): void
    {
        $this->postJson('/api/admin/stocks/catalog/review-name', ['ingredient_name_vi' => 'Xá xíu ver 2'])->assertOk()->assertJsonPath('valid', false)->assertJsonPath('name_en', '');
        $this->postJson('/api/admin/stocks/catalog', $this->payload('Xá xíu ver 2'))->assertUnprocessable()->assertJsonValidationErrors('ingredient_name_vi');
        Http::assertNothingSent();
        $this->assertSame(0, Ingredient::count());
    }

    public function test_ai_rejection_is_localized_and_rename_cannot_bypass_it(): void
    {
        $this->ai(['valid' => false, 'name_en' => '', 'reason_vi' => 'Tên này không xác định được nguyên liệu.', 'reason_en' => 'This name does not identify an ingredient.']);
        $ingredient = Ingredient::create(['ingredient_key' => 'rice-existing', 'ingredient_name_vi' => 'Gạo', 'ingredient_name' => 'Rice']);
        $this->withHeader('Accept-Language', 'en')->postJson('/api/admin/stocks/catalog/review-name', ['ingredient_name_vi' => 'asdfgh'])->assertOk()->assertJsonPath('valid', false)->assertJsonPath('message', 'This name does not identify an ingredient.');
        $this->withHeader('Accept-Language', 'vi')->putJson('/api/admin/stocks/catalog/'.$ingredient->ingredient_id, $this->payload('asdfgh'))->assertUnprocessable()->assertJsonPath('errors.ingredient_name_vi.0', 'Tên này không xác định được nguyên liệu.');
        $this->assertSame('Gạo', $ingredient->fresh()->ingredient_name_vi);
    }

    public function test_brand_water_can_be_translated_without_renaming_the_vietnamese_input(): void
    {
        $this->ai(['valid' => true, 'name_en' => 'Aquafina bottled water', 'reason_vi' => '', 'reason_en' => '']);
        $this->postJson('/api/admin/stocks/catalog', array_replace($this->payload('Nước Aquafina'), ['stock_kind' => 'liquid', 'quantity_unit' => 'ml', 'purchase_unit' => 'bottle', 'purchase_to_stock_factor' => '500']))->assertCreated()->assertJsonPath('data.ingredient_name_vi', 'Nước Aquafina')->assertJsonPath('data.ingredient_name', 'Aquafina bottled water');
    }

    public function test_ai_failure_does_not_allow_an_unverified_save(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 503)]);
        $this->postJson('/api/admin/stocks/catalog/review-name', ['ingredient_name_vi' => 'Gạo'])->assertStatus(503);
        $this->postJson('/api/admin/stocks/catalog', $this->payload('Gạo'))->assertStatus(503);
        $this->assertSame(0, Ingredient::count());
    }

    public function test_customer_cannot_use_admin_name_review(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user']));
        $this->postJson('/api/admin/stocks/catalog/review-name', ['ingredient_name_vi' => 'Gạo'])->assertForbidden();
        Http::assertNothingSent();
    }
}
