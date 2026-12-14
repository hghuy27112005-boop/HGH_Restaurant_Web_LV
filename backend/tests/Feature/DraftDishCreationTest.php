<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\DishRecipeVersion;
use App\Models\Ingredient;
use App\Models\User;
use App\Services\GeminiChatbotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DraftDishCreationTest extends TestCase
{
    use RefreshDatabase;

    private int $typeId;
    private string $photo = 'draft-creation-test.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        $this->typeId = DB::table('dish_types')->insertGetId(['type_name' => 'Draft test', 'supports_tiered_portions' => true], 'type_id');
        Sanctum::actingAs(User::create(['username' => 'Draft admin', 'email' => 'draft-admin@test.local', 'role' => 'admin']));
        copy(public_path('dishes/00.jpg'), public_path('dishes/'.$this->photo));
        $this->mock(GeminiChatbotService::class, function ($mock) {
            $mock->shouldReceive('detectsInappropriateName')->andReturn(false);
            $mock->shouldReceive('validateDishContentLanguage')->andReturn([true]);
            $mock->shouldReceive('validateRecipeQuality')->andReturn(['appropriate' => true, 'meaningful' => true]);
            $mock->shouldReceive('analyzeDishIngredients')->andReturn(['valid' => true, 'ingredients' => []]);
            $mock->shouldReceive('translateDishContent')->andReturn(['dish_name' => 'Test stew', 'ingredients' => 'Beef', 'recipe_instructions' => 'Simmer the beef.']);
        });
    }

    protected function tearDown(): void
    {
        @unlink(public_path('dishes/'.$this->photo));
        parent::tearDown();
    }

    private function ingredient(string $vi = 'Thịt bò', string $en = 'Beef'): Ingredient
    {
        return Ingredient::create(['ingredient_key' => $en, 'ingredient_name_vi' => $vi, 'ingredient_name' => $en,
            'approval_status' => 'approved', 'stock_kind' => 'solid', 'quantity_unit' => 'g',
            'quantity_category' => 'protein', 'quantity_step' => 10, 'cost_per_unit' => 100,
            'preparation_basis' => 'input_weight', 'aliases' => [], 'is_active' => true]);
    }

    private function snapshot(?Ingredient $ingredient = null): array
    {
        return ['dish_name' => 'Bò hầm thử', 'dish_name_en' => 'Test beef stew', 'language' => 'vi',
            'type_id' => $this->typeId, 'price' => 30000, 'image_url' => $this->photo,
            'ingredients_text' => 'Thịt bò', 'ingredients_text_en' => 'Beef',
            'instructions' => 'Hầm thịt bò.', 'instructions_en' => 'Simmer the beef.',
            'price_profile' => ['price_group' => 'medium', 'prices' => ['low' => 25000, 'standard' => 30000, 'high' => 40000],
                'minimum_gross_margin_percent' => 10, 'tax_percent_included' => 0, 'fixed_cost_per_serving' => 0],
            'ingredients' => [['ingredient_id' => $ingredient?->ingredient_id, 'name_vi' => 'Thịt bò', 'name_en' => 'Beef',
                'role' => 'required_fixed', 'quantities' => ['unit' => 'g', 'low' => 50, 'standard' => 100, 'high' => 150]]]];
    }

    private function save(array $snapshot): array
    {
        return $this->postJson('/api/admin/dish-recipe-drafts', $snapshot)->assertCreated()->json();
    }

    public function test_draft_keeps_unknown_ingredients_and_resolves_them_when_inventory_is_created(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['ingredients'][] = ['ingredient_id' => null, 'name_vi' => 'Cà rốt', 'name_en' => 'Carrot', 'role' => 'optional', 'quantities' => ['unit' => 'g', 'low' => 1, 'standard' => 1, 'high' => 1]];
        unset($snapshot['image_url']);
        $saved = $this->save($snapshot);
        $id = $saved['dish_id'];
        $this->getJson("/api/admin/dishes/$id/recipe-drafts/latest")->assertOk()
            ->assertJsonCount(2, 'data.snapshot.ingredients')->assertJsonPath('data.snapshot.ingredients.0.ingredient_id', null);
        $beef = $this->ingredient();
        $this->getJson("/api/admin/dishes/$id/recipe-drafts/latest")->assertOk()
            ->assertJsonPath('data.snapshot.ingredients.0.ingredient_id', $beef->ingredient_id)
            ->assertJsonPath('data.snapshot.ingredients.1.ingredient_id', null);
        $this->getJson('/api/admin/dishes')->assertOk()->assertJsonFragment(['dish_id' => $id, 'is_active' => false]);
        $this->assertDatabaseCount('ingredients', 1);
    }

    public function test_winning_proposal_can_be_drafted_before_inventory_and_only_sold_after_receipt(): void
    {
        $suggestionId = DB::table('admin_dish_suggestions')->insertGetId([
            'cycle_key' => '2026-10', 'type_id' => $this->typeId, 'language' => 'vi',
            'dish_name' => 'Bò hầm thử', 'image_url' => 'dish-proposals/winner.jpg',
            'ingredients' => 'Thịt bò', 'recipe_instructions' => 'Hầm thịt bò.', 'vote_count' => 19,
        ]);
        $saved = $this->postJson('/api/admin/dish-recipe-drafts', [
            ...$this->snapshot(), 'suggestion_id' => $suggestionId,
        ])->assertCreated()->assertJsonPath('status', 'draft')->json();
        $id = $saved['dish_id'];
        $this->assertDatabaseCount('ingredients', 0);
        $this->assertDatabaseCount('ingredient_stocks', 0);
        $this->assertDatabaseHas('admin_dish_suggestions', ['id' => $suggestionId, 'dish_id' => $id, 'status' => 'approved']);
        $this->getJson("/api/admin/dishes/$id/recipe-drafts/latest")->assertOk()
            ->assertJsonPath('data.snapshot.ingredients.0.ingredient_id', null);
        $this->postJson("/api/admin/dishes/$id/recipe-drafts/1/publish")->assertUnprocessable();
        $this->postJson("/api/admin/dishes/$id/toggle-status")->assertUnprocessable();

        $ingredient = $this->ingredient();
        $this->getJson("/api/admin/dishes/$id/recipe-drafts/latest")->assertOk()
            ->assertJsonPath('data.snapshot.ingredients.0.ingredient_id', $ingredient->ingredient_id);
        $this->postJson("/api/admin/dishes/$id/recipe-drafts/1/publish")->assertOk()->assertJsonPath('is_active', false);
        $this->postJson("/api/admin/dishes/$id/toggle-status")->assertUnprocessable();
        app(\App\Services\InventoryLedgerService::class)->receivePurchase(
            $ingredient->ingredient_id, 1000, 'g', 100000, null,
            expiryDate: now()->addMonth()->toDateString(), standardUnit: true
        );
        $this->postJson("/api/admin/dishes/$id/toggle-status")->assertOk()->assertJsonPath('is_active', true);
        $this->assertDatabaseCount('dishes', 1);
    }

    public function test_draft_cannot_be_shown_or_deleted(): void
    {
        $saved = $this->save($this->snapshot());
        $id = $saved['dish_id'];
        $this->postJson("/api/admin/dishes/$id/toggle-status")->assertUnprocessable();
        $this->deleteJson("/api/admin/dishes/$id")->assertUnprocessable();
        $this->assertDatabaseHas('dishes', ['dish_id' => $id, 'is_active' => false]);
    }

    public function test_creation_without_stock_keeps_dish_hidden_and_show_still_checks_stock(): void
    {
        $ingredient = $this->ingredient();
        // The draft originally contains a name only; creation resolves the current catalog.
        $saved = $this->save($this->snapshot());
        $id = $saved['dish_id'];
        $this->postJson("/api/admin/dishes/$id/recipe-drafts/1/publish")->assertOk()->assertJsonPath('is_active', false);
        $this->assertDatabaseHas('dish_recipe_versions', ['dish_id' => $id, 'status' => 'published']);
        $this->assertDatabaseHas('dish_recipe_measurements', ['dish_id' => $id, 'ingredient_id' => $ingredient->ingredient_id, 'quantity_standard' => 100]);
        $this->postJson("/api/admin/dishes/$id/toggle-status")->assertUnprocessable();
        $this->assertFalse(Dish::findOrFail($id)->is_active);
    }

    public function test_create_checks_every_required_field_and_never_partially_creates_recipe(): void
    {
        $ingredient = $this->ingredient();
        $base = $this->snapshot($ingredient);
        $cases = [
            ['image_url' => ''],
            ['price_profile.minimum_gross_margin_percent' => 0],
            ['price_profile.tax_percent_included' => 11],
            ['price_profile.fixed_cost_per_serving' => 999999],
            ['price_profile.prices.high' => 100],
            ['ingredients.0.ingredient_id' => 999999, 'ingredients.0.name_vi' => 'Chưa có', 'ingredients.0.name_en' => 'Missing'],
            ['ingredients.0.quantities.standard' => null],
            ['ingredients.0.quantities.low' => 200],
            ['instructions' => '', 'instructions_en' => ''],
        ];
        foreach ($cases as $changes) {
            $snapshot = $base;
            foreach ($changes as $path => $value) data_set($snapshot, $path, $value);
            $saved = $this->save($snapshot);
            $id = $saved['dish_id'];
            $this->postJson("/api/admin/dishes/$id/recipe-drafts/1/publish")->assertUnprocessable();
            $this->assertDatabaseHas('dish_recipe_versions', ['dish_id' => $id, 'status' => 'draft']);
            $this->assertDatabaseMissing('dish_recipe_measurements', ['dish_id' => $id]);
        }
        $this->assertSame(0, DishRecipeVersion::where('status', 'published')->count());
    }

    public function test_unapproved_and_ambiguous_ingredients_do_not_pass_creation(): void
    {
        $ingredient = $this->ingredient();
        $ingredient->update(['approval_status' => 'pending']);
        $saved = $this->save($this->snapshot($ingredient));
        $url = '/api/admin/dishes/'.$saved['dish_id'].'/recipe-drafts/1/publish';
        $this->postJson($url, [], ['Accept-Language' => 'vi'])->assertUnprocessable()
            ->assertJsonPath('errors.recipe', ['Món ăn có nguyên liệu không tồn tại trong kho']);
        $this->postJson($url, [], ['Accept-Language' => 'en'])->assertUnprocessable()
            ->assertJsonPath('errors.recipe', ['The dish contains ingredients that do not exist in inventory.']);
        $ingredient->update(['approval_status' => 'approved']);
        $other = $this->ingredient('Bò khác', 'Other beef');
        $other->update(['aliases' => ['Beef']]);
        $snapshot = $this->snapshot();
        $snapshot['ingredients'][0]['name_vi'] = '';
        $saved = $this->save($snapshot);
        $this->postJson('/api/admin/dishes/'.$saved['dish_id'].'/recipe-drafts/1/publish', [], ['Accept-Language' => 'en'])->assertUnprocessable()
            ->assertJsonPath('errors.recipe', ['The dish contains ingredients that do not exist in inventory.']);
    }
    public function test_legacy_discard_endpoint_never_deletes_catalog_ingredients(): void
    {
        $ingredient = $this->ingredient();
        $ingredient->update(['is_active' => false, 'approval_status' => 'pending']);
        $this->postJson('/api/admin/dishes/discard-confirmed-ingredients', ['ingredient_ids' => [$ingredient->ingredient_id]])
            ->assertOk()->assertJsonPath('deleted_count', 0);
        $this->assertDatabaseHas('ingredients', ['ingredient_id' => $ingredient->ingredient_id]);
    }

    public function test_customer_proposal_can_preview_unknown_names_without_creating_inventory(): void
    {
        $customer = User::create(['username' => 'Proposal customer', 'email' => 'proposal-draft@test.local']);
        Sanctum::actingAs($customer);
        $sequenceBefore = DB::selectOne('SELECT last_value, is_called FROM ingredients_ingredient_id_seq');
        $token = (string) \Illuminate\Support\Str::uuid();
        \Illuminate\Support\Facades\Cache::put('dish-proposal-draft:'.$customer->user_id.':'.$token, [
            'cycle' => now()->format('Y-m'), 'language' => 'vi', 'dish_name' => 'Món mới',
        ], now()->addMinutes(30));
        $this->mock(GeminiChatbotService::class, function ($mock) {
            $mock->shouldReceive('validateDishContentLanguage')->once()->andReturn([true]);
            $mock->shouldReceive('generateRecipe')->once()->with('Món mới', ['Nguyên liệu lạ'], 'vi')->andReturn('Nấu nguyên liệu.');
        });
        $confirmation = $this->postJson('/api/dish-proposals/confirm-ingredients', [
            'draft_token' => $token, 'language' => 'vi', 'ingredients' => [['name_vi' => 'Nguyên liệu lạ', 'role' => 'required_fixed']],
        ])->assertOk()->assertJsonPath('ingredients.0.ingredient_id', null)->json('confirmation_token');
        $this->postJson('/api/dish-proposals/preview-recipe', ['draft_token' => $token, 'confirmation_token' => $confirmation])
            ->assertOk()->assertJsonPath('recipe_instructions', 'Nấu nguyên liệu.');
        $this->assertDatabaseCount('ingredients', 0);
        $this->assertEquals($sequenceBefore, DB::selectOne('SELECT last_value, is_called FROM ingredients_ingredient_id_seq'));
    }

    public function test_repeated_recipe_confirmation_reuses_one_ai_request_but_changed_name_does_not(): void
    {
        $ingredient = $this->ingredient();
        $this->mock(GeminiChatbotService::class, function ($mock) use ($ingredient) {
            $mock->shouldReceive('generateRecipeDraftWithQuantities')->twice()->andReturn([
                'recipe_instructions' => 'Hầm thịt bò.',
                'quantity_suggestions' => [['ingredient_id' => $ingredient->ingredient_id, 'unit' => 'g', 'low' => 50, 'standard' => 100, 'high' => 150]],
            ]);
        });
        $payload = ['dish_name' => 'Bò hầm', 'language' => 'vi', 'type_id' => $this->typeId,
            'ingredients' => [['ingredient_id' => $ingredient->ingredient_id, 'name' => 'Thịt bò']]];
        foreach ([1, 2] as $attempt) {
            $this->postJson('/api/admin/dishes/preview-tiered-recipe', $payload)->assertOk()
                ->assertJsonPath('quantity_suggestions.'.$ingredient->ingredient_id.'.standard', 100);
        }
        $payload['dish_name'] = 'Bò hầm rau củ';
        $this->postJson('/api/admin/dishes/preview-tiered-recipe', $payload)->assertOk();
    }

    public function test_provider_failure_keeps_manual_recipe_entry_and_does_not_retry_on_every_click(): void
    {
        $ingredient = $this->ingredient();
        $this->mock(GeminiChatbotService::class, fn ($mock) => $mock->shouldReceive('generateRecipeDraftWithQuantities')->once()->andThrow(new \RuntimeException('Provider busy')));
        $payload = ['dish_name' => 'Bò hầm', 'language' => 'vi', 'type_id' => $this->typeId,
            'ingredients' => [['ingredient_id' => $ingredient->ingredient_id, 'name' => 'Thịt bò']]];
        foreach ([1, 2] as $attempt) {
            $this->postJson('/api/admin/dishes/preview-tiered-recipe', $payload)->assertOk()
                ->assertJsonPath('recipe_status', 'manual_required')->assertJsonPath('quantity_suggestions_status', 'manual_required');
        }
    }

    public function test_analysis_reuses_identical_photo_and_resolves_inventory_created_after_the_first_request(): void
    {
        $this->mock(GeminiChatbotService::class, fn ($mock) => $mock->shouldReceive('analyzeDishIngredients')->once()->andReturn([
            'valid' => true, 'ingredients' => [['name_vi' => 'Thịt bò', 'name_en' => 'Beef', 'role' => 'required_fixed', 'quantity_category' => 'protein']],
        ]));
        $payload = ['dish_name' => 'Bò hầm', 'language' => 'vi',
            'image' => \Illuminate\Http\UploadedFile::fake()->createWithContent('dish.jpg', file_get_contents(public_path('dishes/'.$this->photo)))];
        $this->post('/api/admin/dishes/analyze-ingredients', $payload, ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('ingredients.0.ingredient_id', null);
        $ingredient = $this->ingredient();
        $this->post('/api/admin/dishes/analyze-ingredients', $payload, ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('ingredients.0.ingredient_id', $ingredient->ingredient_id);
    }

    public function test_analyzing_saved_draft_reads_snapshot_without_ai_or_creating_inventory_rules(): void
    {
        $saved = $this->save($this->snapshot());
        $sequenceBefore = DB::selectOne('SELECT last_value, is_called FROM ingredients_ingredient_id_seq');
        $this->mock(GeminiChatbotService::class)->shouldNotReceive('analyzeDishIngredients');
        $this->postJson('/api/admin/dishes/analyze-ingredients', ['dish_id' => $saved['dish_id'], 'dish_name' => 'Bò hầm thử', 'language' => 'vi'])
            ->assertOk()->assertJsonPath('source', 'draft')->assertJsonPath('ingredients.0.ingredient_id', null);
        $this->assertDatabaseCount('ingredients', 0);
        $this->assertDatabaseCount('dish_ingredient_rules', 0);
        $this->assertEquals($sequenceBefore, DB::selectOne('SELECT last_value, is_called FROM ingredients_ingredient_id_seq'));
    }

    public function test_new_fixed_price_type_is_respected_when_generating_suggestions(): void
    {
        $ingredient = $this->ingredient();
        $fixedType = DB::table('dish_types')->insertGetId(['type_name' => 'Fixed test', 'supports_tiered_portions' => false], 'type_id');
        $this->mock(GeminiChatbotService::class, function ($mock) use ($ingredient) {
            $mock->shouldReceive('generateRecipeDraftWithQuantities')->once()->withArgs(fn ($name, $rows, $targets, $language) => $targets[0]['portion_rule'] === 'fixed')->andReturn([
                'recipe_instructions' => 'Hầm thịt bò.',
                'quantity_suggestions' => [['ingredient_id' => $ingredient->ingredient_id, 'unit' => 'g', 'low' => 100, 'standard' => 100, 'high' => 100]],
            ]);
        });
        $this->postJson('/api/admin/dishes/preview-tiered-recipe', ['dish_name' => 'Bò hầm', 'language' => 'vi', 'type_id' => $fixedType,
            'ingredients' => [['ingredient_id' => $ingredient->ingredient_id, 'name' => 'Thịt bò']]])
            ->assertOk()->assertJsonPath('quantity_suggestions_status', 'draft_suggestions');
    }

    public function test_recipe_category_is_editable_without_changing_the_inventory_category_or_unit(): void
    {
        $ingredient = $this->ingredient();
        $ingredient->update(['quantity_category' => 'fixed']);
        $this->postJson('/api/admin/dishes/confirm-ingredients', ['language' => 'vi', 'ingredients' => [[
            'ingredient_id' => $ingredient->ingredient_id, 'name_vi' => 'Thịt bò', 'role' => 'required_fixed', 'quantity_category' => 'starch',
        ]]])->assertOk()->assertJsonPath('ingredients.0.quantity_category', 'starch')->assertJsonPath('ingredients.0.quantity_unit', 'g');
        $snapshot = $this->snapshot($ingredient);
        $snapshot['ingredients'][0]['quantity_category'] = 'starch';
        $saved = $this->save($snapshot);
        $id = $saved['dish_id'];
        $this->getJson("/api/admin/dishes/$id/recipe-drafts/latest")->assertOk()->assertJsonPath('data.snapshot.ingredients.0.quantity_category', 'starch');
        $this->postJson("/api/admin/dishes/$id/recipe-drafts/1/publish")->assertOk();
        $this->assertDatabaseHas('dish_recipe_measurements', ['dish_id' => $id, 'ingredient_id' => $ingredient->ingredient_id, 'is_variable' => true]);
        $this->assertSame('fixed', $ingredient->fresh()->quantity_category);
        $this->assertSame('g', $ingredient->fresh()->quantity_unit);
        $this->getJson('/api/admin/dishes')->assertOk()->assertJsonPath('0.recipe_quantity_categories.'.$ingredient->ingredient_id, 'starch');
        $this->postJson('/api/admin/dishes/'.$id, [
            'dish_name' => $snapshot['dish_name'], 'type_id' => $this->typeId, 'price' => 30000, 'language' => 'vi',
            'ingredients' => [['ingredient_id' => $ingredient->ingredient_id, 'name' => 'Thịt bò', 'role' => 'required_fixed']],
            'recipe_instructions' => 'Hầm thịt bò.',
            'tiered_recipe' => json_encode([
                ...$snapshot['price_profile'],
                'quantities' => [['ingredient_id' => $ingredient->ingredient_id, 'category' => 'protein', 'unit' => 'g']],
                'measurements' => [$ingredient->ingredient_id => ['low' => 60, 'standard' => 100, 'high' => 160]],
            ]),
        ])->assertOk();
        $this->getJson('/api/admin/dishes')->assertOk()->assertJsonPath('0.recipe_quantity_categories.'.$ingredient->ingredient_id, 'protein');
        $this->getJson("/api/admin/dishes/$id/recipe-drafts/latest")->assertOk()->assertJsonPath('data', null);
        $this->assertSame('fixed', $ingredient->fresh()->quantity_category);
    }

    public function test_ai_suggestions_follow_the_category_selected_for_this_dish(): void
    {
        $ingredient = $this->ingredient();
        $ingredient->update(['quantity_category' => 'fixed']);
        $this->mock(GeminiChatbotService::class, function ($mock) use ($ingredient) {
            $mock->shouldReceive('generateRecipeDraftWithQuantities')->once()->withArgs(fn ($name, $rows, $targets, $language) => $targets[0]['portion_rule'] === 'variable')->andReturn([
                'recipe_instructions' => 'Hầm thịt bò.',
                'quantity_suggestions' => [['ingredient_id' => $ingredient->ingredient_id, 'unit' => 'g', 'low' => 60, 'standard' => 100, 'high' => 150]],
            ]);
        });
        $this->postJson('/api/admin/dishes/preview-tiered-recipe', ['dish_name' => 'Bò hầm', 'language' => 'vi', 'type_id' => $this->typeId,
            'ingredients' => [['ingredient_id' => $ingredient->ingredient_id, 'name' => 'Thịt bò', 'quantity_category' => 'starch']]])
            ->assertOk()->assertJsonPath('quantity_suggestions_status', 'draft_suggestions');
    }

    public function test_active_dish_must_be_hidden_before_delete_and_before_order_reference_checks(): void
    {
        $ingredient = $this->ingredient();
        $saved = $this->save($this->snapshot($ingredient));
        $id = $saved['dish_id'];
        $this->postJson("/api/admin/dishes/$id/recipe-drafts/1/publish")->assertOk();
        Dish::whereKey($id)->update(['is_active' => true]);
        $orderChecks = 0;
        DB::listen(function ($query) use (&$orderChecks) {
            if (str_contains($query->sql, 'order_items')) $orderChecks++;
        });
        $this->deleteJson("/api/admin/dishes/$id", [], ['Accept-Language' => 'vi'])->assertConflict()
            ->assertJsonPath('code', 'dish_must_be_hidden')->assertJsonPath('message', 'Vui lòng cho ẩn món trước khi xóa');
        $this->deleteJson("/api/admin/dishes/$id", [], ['Accept-Language' => 'en'])->assertConflict()
            ->assertJsonPath('message', 'Please hide the dish before deleting it.');
        $this->assertSame(0, $orderChecks);
        $this->assertDatabaseHas('dishes', ['dish_id' => $id]);
        Dish::whereKey($id)->update(['is_active' => false]);
        $this->deleteJson("/api/admin/dishes/$id")->assertOk();
        $this->assertGreaterThan(0, $orderChecks);
        $this->assertSoftDeleted('dishes', ['dish_id' => $id]);
    }

    public function test_create_checks_budget_before_saving_any_draft_and_leaves_existing_draft_unchanged(): void
    {
        $ingredient = $this->ingredient();
        $snapshot = $this->snapshot($ingredient);
        $snapshot['ingredients'][0]['quantities'] = ['unit'=>'g','low'=>1000,'standard'=>2000,'high'=>3000];
        $this->postJson('/api/admin/dish-recipe-drafts',[...$snapshot,'create_now'=>true],['Accept-Language'=>'vi'])->assertUnprocessable()
            ->assertJsonPath('errors.recipe_budget.0','Định lượng nguyên liệu đang vượt ngân sách ở các mức giá: Nhỏ, Vừa, Lớn');
        $this->assertDatabaseCount('dishes',0);
        $this->assertDatabaseCount('dish_recipe_versions',0);
        $ingredient->update(['cost_per_unit'=>null]);
        $this->postJson('/api/admin/dish-recipe-drafts',[...$snapshot,'create_now'=>true])->assertUnprocessable()->assertJsonValidationErrors('recipe_budget');
        $this->assertDatabaseCount('dish_recipe_versions',0);
        $ingredient->update(['cost_per_unit'=>100]);
        $saved = $this->save($snapshot); // Explicit save draft is still allowed.
        $this->postJson('/api/admin/dish-recipe-drafts',[...$snapshot,'dish_id'=>$saved['dish_id'],'create_now'=>true])->assertUnprocessable();
        $this->assertDatabaseCount('dish_recipe_versions',1);
        $this->assertDatabaseHas('dish_recipe_versions',['dish_id'=>$saved['dish_id'],'version'=>1,'status'=>'draft']);
    }

    public function test_create_and_publish_are_atomic_even_when_a_later_validation_fails(): void
    {
        $ingredient = $this->ingredient();
        $snapshot = $this->snapshot($ingredient);
        $snapshot['image_url'] = '';
        $this->postJson('/api/admin/dish-recipe-drafts',[...$snapshot,'create_now'=>true])->assertUnprocessable();
        $this->assertDatabaseCount('dishes',0);
        $this->assertDatabaseCount('dish_recipe_versions',0);
        $ingredient->update(['purchase_unit'=>'kg','purchase_to_stock_factor'=>1000]);
        app(\App\Services\InventoryLedgerService::class)->receivePurchase($ingredient->ingredient_id,1,'kg',100000,null);
        $response = $this->postJson('/api/admin/dish-recipe-drafts',[...$this->snapshot($ingredient),'create_now'=>true])->assertCreated()->assertJsonPath('status','published');
        $this->assertDatabaseCount('dish_recipe_versions',1);
        $this->assertDatabaseHas('dishes',['dish_id'=>$response->json('dish_id'),'is_active'=>false]);
    }

    public function test_over_budget_draft_keeps_every_quantity_but_publish_checks_all_three_tiers(): void
    {
        $ingredient = $this->ingredient();
        $snapshot = $this->snapshot($ingredient);
        $snapshot['ingredients'][0]['quantities'] = ['unit'=>'g','low'=>1000,'standard'=>2000,'high'=>3000];
        $saved = $this->save($snapshot);
        $this->postJson('/api/admin/dishes/'.$saved['dish_id'].'/recipe-drafts/1/publish')->assertUnprocessable()->assertJsonPath('errors.recipe_budget.0','Định lượng nguyên liệu đang vượt ngân sách ở các mức giá: Nhỏ, Vừa, Lớn')->assertJsonCount(1,'errors.recipe_budget');
        $this->getJson('/api/admin/dishes/'.$saved['dish_id'].'/recipe-drafts/latest')->assertOk()->assertJsonPath('data.snapshot.ingredients.0.quantities.high',3000);
        $this->assertDatabaseMissing('dish_recipe_measurements',['dish_id'=>$saved['dish_id']]);
    }

    public function test_incomplete_drafts_preserve_progress_but_cannot_be_published(): void
    {
        foreach (['recipe', 'quantities', 'one_quantity', 'unit', 'ingredients', 'all'] as $missing) {
            $snapshot = $this->snapshot();
            if (in_array($missing, ['recipe', 'all'])) unset($snapshot['instructions'], $snapshot['instructions_en']);
            if ($missing === 'quantities') unset($snapshot['ingredients'][0]['quantities']);
            if ($missing === 'one_quantity') $snapshot['ingredients'][0]['quantities']['high'] = null;
            if ($missing === 'unit') $snapshot['ingredients'][0]['quantities']['unit'] = '';
            if (in_array($missing, ['ingredients', 'all'])) $snapshot['ingredients'] = [];
            $saved = $this->save($snapshot);
            $draft = $this->getJson('/api/admin/dishes/'.$saved['dish_id'].'/recipe-drafts/latest')->assertOk()->json('data.snapshot');
            $this->assertCount(count($snapshot['ingredients']), $draft['ingredients']);
            $this->assertSame($snapshot['instructions'] ?? '', $draft['instructions']);
            if ($missing === 'one_quantity') $this->assertNull($draft['ingredients'][0]['quantities']['high']);
            $this->postJson('/api/admin/dishes/'.$saved['dish_id'].'/recipe-drafts/'.$saved['version'].'/publish')->assertUnprocessable();
            $this->assertDatabaseHas('dishes', ['dish_id'=>$saved['dish_id'], 'is_active'=>false]);
        }
        $this->assertDatabaseCount('ingredients', 0);
    }

    public function test_dish_stock_modal_returns_the_same_inventory_rows_for_the_selected_dish_only(): void
    {
        $beef = $this->ingredient();
        $unrelated = $this->ingredient('Nấm khác', 'Other mushrooms');
        $snapshot = $this->snapshot($beef);
        $snapshot['ingredients'][] = ['ingredient_id' => null, 'name_vi' => 'Cà rốt tím', 'name_en' => 'Purple carrot', 'role' => 'optional',
            'quantities' => ['unit' => 'g', 'low' => 5, 'standard' => 10, 'high' => 15]];
        $id = $this->save($snapshot)['dish_id'];
        $sequenceBefore = DB::selectOne('SELECT last_value, is_called FROM ingredients_ingredient_id_seq');
        $url = "/api/admin/dishes/$id/ingredient-stock";
        $stock = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ingredient_id', $beef->ingredient_id)->assertJsonPath('missing_ingredients.0.name_vi', 'Cà rốt tím')->assertJsonPath('missing_ingredients.0.name_en', 'Purple carrot')->json('data');
        $catalog = $this->getJson('/api/admin/stocks/ingredients/by-date')->assertOk()->json('data');
        $this->assertEquals(collect($catalog)->firstWhere('ingredient_id', $beef->ingredient_id), $stock[0]);
        $this->assertEquals($sequenceBefore, DB::selectOne('SELECT last_value, is_called FROM ingredients_ingredient_id_seq'));
        $carrot = $this->ingredient('Cà rốt tím', 'Purple carrot');
        $stock = $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonCount(0, 'missing_ingredients')->json('data');
        $this->assertEqualsCanonicalizing([$beef->ingredient_id, $carrot->ingredient_id], array_column($stock, 'ingredient_id'));
        $this->assertNotContains($unrelated->ingredient_id, array_column($stock, 'ingredient_id'));
        $this->postJson("/api/admin/dishes/$id/recipe-drafts/1/publish")->assertOk()->assertJsonPath('is_active', false);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $beef->update(['is_discontinued' => true]);
        $stock = $this->getJson($url)->assertOk()->json('data');
        $this->assertTrue(collect($stock)->firstWhere('ingredient_id', $beef->ingredient_id)['is_discontinued']);
        $legacy = Dish::create(['dish_name' => 'Bò nháp cũ', 'type_id' => $this->typeId, 'price' => 30000, 'image_url' => '', 'is_active' => false]);
        DishRecipeVersion::create(['dish_id' => $legacy->dish_id, 'version' => 1, 'status' => 'draft', 'snapshot' => ['ingredients' => [['ingredient_id' => $beef->ingredient_id]]]]);
        $this->getJson('/api/admin/dishes/'.$legacy->dish_id.'/ingredient-stock')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/dishes/999999/ingredient-stock')->assertNotFound();
        $this->getJson('/api/admin/stocks/ingredients/by-dish?dish_name=beef')->assertNotFound();
    }

    public function test_fixed_quantity_error_names_the_ingredient_instead_of_requiring_a_draft_save(): void
    {
        $ingredient=$this->ingredient();
        $snapshot=$this->snapshot($ingredient);
        $snapshot['ingredients'][0]['quantity_category']='fixed';
        $snapshot['ingredients'][0]['quantities']=['unit'=>'g','low'=>260,'standard'=>270,'high'=>280];
        $saved=$this->save($snapshot);
        $this->postJson('/api/admin/dishes/'.$saved['dish_id'].'/recipe-drafts/1/publish',[],['Accept-Language'=>'vi'])->assertUnprocessable()
            ->assertJsonPath('errors.recipe.0','Nguyên liệu cố định phải có cùng định lượng ở cả ba khẩu phần: Thịt bò.');
    }

    public function test_atomic_creation_translates_only_at_create_and_translation_failure_keeps_original_draft(): void
    {
        $ingredient=$this->ingredient();
        $snapshot=$this->snapshot($ingredient);
        unset($snapshot['dish_name_en'],$snapshot['instructions_en'],$snapshot['ingredients_text_en']);
        $this->mock(GeminiChatbotService::class)->shouldNotReceive('translateDishContent');
        $saved=$this->save($snapshot);
        $snapshot['dish_id']=$saved['dish_id'];
        $this->mock(GeminiChatbotService::class,fn ($mock) => $mock->shouldReceive('translateDishContent')->once()->andThrow(new \RuntimeException('Provider unavailable')));
        $this->postJson('/api/admin/dish-recipe-drafts',[...$snapshot,'create_now'=>true])->assertStatus(503)->assertJsonPath('code','translation_unavailable');
        $this->assertDatabaseCount('dish_recipe_versions',1);
        $this->assertDatabaseHas('dish_recipe_versions',['dish_id'=>$saved['dish_id'],'version'=>1,'status'=>'draft']);
        $this->assertDatabaseMissing('dish_recipe_measurements',['dish_id'=>$saved['dish_id']]);
    }

    public function test_draft_saves_do_not_translate_and_creation_translates_once_into_a_new_immutable_revision(): void
    {
        $ingredient = $this->ingredient();
        $snapshot = $this->snapshot($ingredient);
        unset($snapshot['dish_name_en'], $snapshot['ingredients_text_en'], $snapshot['instructions_en']);
        $this->mock(GeminiChatbotService::class)->shouldNotReceive('translateDishContent');
        $saved = $this->save($snapshot);
        $id = $saved['dish_id'];
        $snapshot['dish_id'] = $id;
        $this->save($snapshot);
        $this->assertEmpty(DishRecipeVersion::where('dish_id', $id)->where('version', 2)->firstOrFail()->snapshot['dish_name_en'] ?? '');
        $this->mock(GeminiChatbotService::class, function ($mock) {
            $mock->shouldReceive('translateDishContent')->once()->with('Bò hầm thử', 'Thịt bò', 'Hầm thịt bò.', 'vi')
                ->andReturn(['dish_name' => 'Test beef stew', 'ingredients' => 'Beef', 'recipe_instructions' => 'Simmer the beef.']);
            $mock->shouldReceive('detectsInappropriateName')->andReturn(false);
            $mock->shouldReceive('validateDishContentLanguage')->andReturn([true]);
            $mock->shouldReceive('validateRecipeQuality')->andReturn(['appropriate' => true, 'meaningful' => true]);
            $mock->shouldReceive('analyzeDishIngredients')->andReturn(['valid' => true]);
        });
        $this->postJson("/api/admin/dishes/$id/recipe-drafts/2/publish")->assertOk()->assertJsonPath('is_active', false);
        $this->assertSame('Test beef stew', Dish::findOrFail($id)->dish_name_en);
        $this->assertSame('Simmer the beef.', DishRecipeVersion::where('dish_id', $id)->where('status', 'published')->firstOrFail()->snapshot['instructions_en']);
        $this->assertEmpty(DishRecipeVersion::where('dish_id', $id)->where('version', 2)->firstOrFail()->snapshot['instructions_en'] ?? '');
    }

    public function test_translation_failure_at_creation_keeps_the_source_draft_and_does_not_create_a_live_recipe(): void
    {
        $ingredient = $this->ingredient();
        $snapshot = $this->snapshot($ingredient);
        unset($snapshot['dish_name_en'], $snapshot['ingredients_text_en'], $snapshot['instructions_en']);
        $this->mock(GeminiChatbotService::class)->shouldNotReceive('translateDishContent');
        $id = $this->save($snapshot)['dish_id'];
        $this->mock(GeminiChatbotService::class, fn ($mock) => $mock->shouldReceive('translateDishContent')->once()->andThrow(new \RuntimeException('Provider unavailable')));
        $this->postJson("/api/admin/dishes/$id/recipe-drafts/1/publish")->assertStatus(503)->assertJsonPath('code', 'translation_unavailable');
        $this->assertDatabaseHas('dish_recipe_versions', ['dish_id' => $id, 'version' => 1, 'status' => 'draft']);
        $this->assertDatabaseMissing('dish_recipe_measurements', ['dish_id' => $id]);
        $this->assertFalse(Dish::findOrFail($id)->is_active);
    }

    public function test_english_draft_is_saved_without_translation_and_translated_to_vietnamese_on_creation(): void
    {
        $ingredient = $this->ingredient();
        $snapshot = $this->snapshot($ingredient);
        $snapshot['language'] = 'en';
        $snapshot['dish_name'] = 'Ginger beef stew';
        unset($snapshot['dish_name_en'], $snapshot['ingredients_text'], $snapshot['instructions']);
        $this->mock(GeminiChatbotService::class)->shouldNotReceive('translateDishContent');
        $id = $this->save($snapshot)['dish_id'];
        $this->mock(GeminiChatbotService::class, function ($mock) {
            $mock->shouldReceive('translateDishContent')->once()->with('Ginger beef stew', 'Beef', 'Simmer the beef.', 'en')
                ->andReturn(['dish_name' => 'Bò hầm gừng', 'ingredients' => 'Thịt bò', 'recipe_instructions' => 'Hầm thịt bò với gừng.']);
            $mock->shouldReceive('detectsInappropriateName')->andReturn(false);
            $mock->shouldReceive('validateDishContentLanguage')->andReturn([true]);
            $mock->shouldReceive('validateRecipeQuality')->andReturn(['appropriate' => true, 'meaningful' => true]);
            $mock->shouldReceive('analyzeDishIngredients')->andReturn(['valid' => true]);
        });
        $this->postJson("/api/admin/dishes/$id/recipe-drafts/1/publish")->assertOk();
        $this->assertSame('Bò hầm gừng', Dish::findOrFail($id)->dish_name);
        $this->assertSame('Ginger beef stew', Dish::findOrFail($id)->dish_name_en);
    }

    public function test_soft_delete_preserves_old_orders_reviews_image_and_recipe_and_excludes_new_sale(): void
    {
        $ingredient = $this->ingredient();
        $id = $this->save($this->snapshot($ingredient))['dish_id'];
        $this->postJson("/api/admin/dishes/$id/recipe-drafts/1/publish")->assertOk();
        Dish::whereKey($id)->update(['is_active'=>false]);
        $customer = User::create(['username'=>'history-customer','email'=>'history-customer@test.local','role'=>'user']);
        $order = \App\Models\Order::create(['order_id'=>'DELETE-HISTORY','user_id'=>$customer->user_id,'order_type'=>'delivery','subtotal_price'=>30000]);
        $item = \App\Models\OrderItem::create(['order_id'=>$order->order_id,'dish_id'=>$id,'quantity'=>1,'unit_price'=>30000]);
        $delivery = \App\Models\Delivery::create(['delivery_id'=>'DELETE-DEL','order_id'=>$order->order_id,'address'=>'Test','D_payment_status'=>'paid','delivery_status'=>'completed']);
        $rating = \App\Models\Rating::create(['dish_id'=>$id,'user_id'=>$customer->user_id,'order_item_id'=>$item->order_item_id,'rating'=>5,'comment'=>'Good']);
        $this->deleteJson("/api/admin/dishes/$id")->assertOk();
        $this->assertSoftDeleted('dishes',['dish_id'=>$id]);
        $this->assertNull(Dish::find($id));
        $this->assertSame($id,$item->fresh()->dish->dish_id);
        $this->assertSame($id,$rating->fresh()->dish->dish_id);
        $this->assertFileExists(public_path('dishes/'.$this->photo));
        $this->assertDatabaseHas('dish_recipe_versions',['dish_id'=>$id,'status'=>'published']);
        $this->getJson('/api/admin/dishes')->assertOk()->assertJsonMissing(['dish_id'=>$id]);
        $this->getJson("/api/dishes/$id")->assertNotFound();
        $this->assertFalse(app(\App\Services\SellableDishService::class)->isSellable($id));
        $snapshot = $this->snapshot($ingredient);
        $snapshot['dish_name'] = 'Bò hầm mới';
        $snapshot['dish_name_en'] = 'New beef stew';
        $nextId = $this->save($snapshot)['dish_id'];
        $this->assertGreaterThan($id,$nextId);
        $this->assertSame($id,$item->fresh()->dish_id);
    }

    public function test_soft_delete_is_blocked_until_order_is_terminal_and_keeps_refund_history(): void
    {
        $id = $this->save($this->snapshot($this->ingredient()))['dish_id'];
        $this->postJson("/api/admin/dishes/$id/recipe-drafts/1/publish")->assertOk();
        Dish::whereKey($id)->update(['is_active'=>false]);
        $customer = User::create(['username'=>'open-order','email'=>'open-order@test.local','role'=>'user']);
        $order = \App\Models\Order::create(['order_id'=>'DELETE-OPEN','user_id'=>$customer->user_id,'order_type'=>'delivery','subtotal_price'=>30000]);
        \App\Models\OrderItem::create(['order_id'=>$order->order_id,'dish_id'=>$id,'quantity'=>1,'unit_price'=>30000]);
        $delivery = \App\Models\Delivery::create(['delivery_id'=>'DELETE-OPEN-DEL','order_id'=>$order->order_id,'address'=>'Test','D_payment_status'=>'paid','delivery_status'=>'scheduled']);
        $this->deleteJson("/api/admin/dishes/$id")->assertConflict()->assertJsonPath('code','dish_has_open_orders');
        $delivery->update(['delivery_status'=>'cancelled','D_payment_status'=>'refunded']);
        $refund = \App\Models\RefundRequest::create(['order_id'=>$order->order_id,'user_id'=>$customer->user_id,'refund_method'=>'vnpay','status'=>'refunded','amount'=>30000,'source_payment_method'=>'vnpay','idempotency_key'=>'delete-open','requested_by'=>$customer->user_id,'requested_at'=>now()]);
        $this->deleteJson("/api/admin/dishes/$id")->assertOk();
        $this->assertSame('refunded',$refund->fresh()->status);
        $this->assertSoftDeleted('dishes',['dish_id'=>$id]);
        $this->assertDatabaseHas('order_items',['order_id'=>$order->order_id,'dish_id'=>$id]);
    }

}
