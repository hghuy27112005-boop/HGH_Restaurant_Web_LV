<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\DishIngredientRule;
use App\Models\DishRecipeMeasurement;
use App\Models\DishPriceProfile;
use App\Models\DishRecipeVersion;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\User;
use App\Services\ContentModerationService;
use App\Services\GeminiChatbotService;
use App\Services\TieredRecipeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DynamicRecipeWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function ingredient(string $vi, string $en, bool $active = true): Ingredient
    {
        return Ingredient::create(['ingredient_key' => IngredientStock::keyFor($en), 'ingredient_name' => $en,
            'ingredient_name_vi' => $vi, 'aliases' => [$vi, $en], 'is_active' => $active,
            'stock_kind' => 'solid', 'quantity_unit' => 'g', 'preparation_basis' => 'input_weight', 'approval_status' => 'approved']);
    }

    private function dish(): Dish
    {
        $type = DB::table('dish_types')->insertGetId([
            'type_name' => 'Test', 'supports_tiered_portions' => true,
        ], 'type_id');
        $user = User::create(['username' => 'Chef', 'email' => 'chef@dynamic.test', 'role' => 'admin']);
        Sanctum::actingAs($user);
        return Dish::create(['type_id' => $type, 'dish_name' => 'Bò kho', 'dish_name_en' => 'Vietnamese beef stew', 'image_url' => '00.jpg',
            'ingredients' => 'Nạm bò', 'ingredients_en' => 'Beef brisket', 'recipe_instructions' => 'Hầm bò.', 'recipe_instructions_en' => 'Simmer beef.', 'is_active' => true]);
    }

    private function publishRecipeFixture(Dish $dish): void
    {
        DishRecipeVersion::create([
            'dish_id' => $dish->dish_id, 'version' => 1, 'status' => 'published',
            'snapshot' => ['dish_name' => $dish->dish_name, 'dish_name_en' => $dish->dish_name_en],
            'published_at' => now(),
        ]);
    }

    public function test_fixed_price_creation_checks_the_actual_name_and_photo_at_save(): void
    {
        $existing = $this->dish();
        $type = \App\Models\DishType::create(['type_name' => 'Fixed', 'supports_tiered_portions' => false]);
        $ingredient = $this->ingredient('Đường', 'Sugar');
        $ingredient->update(['cost_per_unit' => 10]); // Keep this test focused on name/photo validation after the budget check.
        $this->mock(GeminiChatbotService::class)
            ->shouldReceive('analyzeDishIngredients')
            ->once()->with('Sai tên món', \Mockery::type(UploadedFile::class), 'vi', \Mockery::type('array'))
            ->andReturn(['valid' => false, 'reason' => 'dish_name_invalid']);

        $this->postJson('/api/admin/dishes', [
            'dish_id' => $existing->dish_id,
            'dish_name' => 'Sai tên món', 'type_id' => $type->type_id, 'price' => 15000, 'language' => 'vi',
            'ingredients' => [['ingredient_id' => $ingredient->ingredient_id, 'name' => 'Đường', 'role' => 'optional']],
            'tiered_recipe' => json_encode(['mode' => 'fixed', 'price' => 15000, 'stock_quantities' => [$ingredient->ingredient_id => 10]]),
            'image' => UploadedFile::fake()->createWithContent('dish.jpg', file_get_contents(public_path('dishes/00.jpg'))),
        ])->assertUnprocessable()->assertJsonPath('code', 'dish_name_invalid');
        $this->assertDatabaseCount('dishes', 1);
    }

    public function test_known_disguised_abuse_is_blocked_in_forms_even_without_gemini(): void
    {
        $dish = $this->dish();
        $this->publishRecipeFixture($dish);
        Http::fake();
        foreach (['Má m', "CỐN\u{200B} LÀI"] as $name) {
            $this->postJson('/api/admin/dishes/confirm-ingredients', [
                'language' => 'vi',
                'ingredients' => [['name_vi' => $name, 'role' => 'optional']],
            ])->assertUnprocessable()->assertJsonValidationErrors('ingredients.0.name_vi');
            $this->assertSame('violation', app(GeminiChatbotService::class)->moderateChat($name)['decision']);
        }
        $this->assertFalse(\App\Services\RestaurantContentPolicy::containsKnownAbuse('Bày cơm và broccoli ra đĩa, thêm má heo.'));
        Http::assertNothingSent();
    }

    public function test_admin_confirmation_reuses_catalog_and_keeps_unknown_ingredients_only_in_the_draft(): void
    {
        $this->dish();
        $beef = $this->ingredient('Nạm bò', 'Beef brisket');
        $this->mock(GeminiChatbotService::class, function ($mock): void {
            $mock->shouldReceive('validateDishContentLanguage')->once()->andReturn([false]);
            $mock->shouldReceive('validateDishContentLanguage')->once()->andReturn([true, true]);
        });
        $this->postJson('/api/admin/dishes/confirm-ingredients', ['language' => 'vi', 'ingredients' => [
            ['name_vi' => 'Beef brisket', 'role' => 'optional'],
        ]])->assertUnprocessable()->assertJsonValidationErrors('ingredients.0.name_vi');
        $this->assertDatabaseCount('ingredients', 1);
        $sequenceBefore = DB::selectOne('SELECT last_value, is_called FROM ingredients_ingredient_id_seq');
        $rows = [['name_vi' => 'Thịt nạm bò', 'role' => 'required_replaceable'], ['name_vi' => 'Hủ tiếu thủ công', 'role' => 'optional']];
        $response = $this->postJson('/api/admin/dishes/confirm-ingredients', ['language' => 'vi', 'ingredients' => $rows])->assertOk();
        $this->assertSame($beef->ingredient_id, $response->json('ingredients.0.ingredient_id'));
        $this->assertFalse($response->json('ingredients.1.created_in_confirmation'));
        $this->assertNull($response->json('ingredients.1.ingredient_id'));
        $this->assertSame('Hủ tiếu thủ công', $response->json('ingredients.1.name_vi'));
        $this->assertDatabaseCount('ingredients', 1);
        $this->postJson('/api/admin/dishes/confirm-ingredients', ['language' => 'vi', 'ingredients' => $rows])->assertOk()
            ->assertJsonPath('ingredients.1.ingredient_id', null);
        $this->assertDatabaseCount('ingredients', 1);
        $this->assertEquals($sequenceBefore, DB::selectOne('SELECT last_value, is_called FROM ingredients_ingredient_id_seq'));
        $this->postJson('/api/admin/dishes/confirm-ingredients', ['language' => 'vi', 'ingredients' => [['name_vi' => '', 'role' => 'optional']]])->assertUnprocessable();
    }

    public function test_gemini_retries_busy_provider_and_returns_both_recipe_languages_in_one_generation(): void
    {
        config(['services.gemini.api_key_admin' => 'test-key', 'services.gemini.api_key_user' => 'test-key', 'services.gemini.retry_delays' => [0]]);
        Http::preventStrayRequests();
        $json = ['recipe_instructions_en' => 'Cook noodles.', 'recipe_instructions_vi' => 'Nấu hủ tiếu.', 'used_ingredients' => ['Hu tieu noodles']];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()->push([], 503)->push(['candidates' => [['content' => ['parts' => [['text' => json_encode($json)]]]]]])]);
        $result = app(GeminiChatbotService::class)->generateRecipeTranslations('Cook the original dish.', ['Hu tieu noodles']);
        $this->assertSame('Cook noodles.', $result['en']);
        $this->assertSame('Nấu hủ tiếu.', $result['vi']);
        Http::assertSentCount(2);
    }

    public function test_gemini_returns_quantity_suggestions_for_more_than_ten_ingredients_in_one_batch(): void
    {
        config(['services.gemini.api_key_admin' => 'test-key', 'services.gemini.api_key_user' => 'test-key', 'services.gemini.retry_delays' => [0]]);
        Http::preventStrayRequests();
        $this->dish();
        $ingredients = [];
        $suggestions = [];
        $ids = [];
        for ($index = 1; $index <= 12; $index++) {
            $ingredient = $this->ingredient("Nguyên liệu {$index}", "Ingredient {$index}");
            $ingredient->update(['quantity_category' => 'protein']);
            $ingredients[] = ['ingredient_id' => $ingredient->ingredient_id, 'name' => $ingredient->ingredient_name_vi];
            $suggestions[] = ['ingredient_id' => $ingredient->ingredient_id, 'unit' => 'g', 'low' => 10, 'standard' => 12, 'high' => 15];
            $ids[] = $ingredient->ingredient_id;
        }
        $responsePayload = [
            'recipe_instructions' => 'Nấu chín tất cả nguyên liệu.', 'used_ingredient_ids' => $ids,
            'quantity_suggestions' => $suggestions,
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($responsePayload)]]]]],
        ], 200)]);

        $response = $this->postJson('/api/admin/dishes/preview-tiered-recipe', [
            'dish_name' => 'Món thử nhiều nguyên liệu', 'language' => 'vi',
            'ingredients' => $ingredients,
        ])->assertOk()->assertJsonPath('draft', true)->assertJsonPath('quantity_suggestions_status', 'draft_suggestions');

        $this->assertCount(12, $response->json('quantity_suggestions'));
        $this->assertTrue($response->json('quantity_suggestions_are_draft'));
        $this->assertSame(0, DishRecipeMeasurement::count(), 'Preview suggestions must not persist recipe quantities.');
        Http::assertSentCount(1);
    }

    public function test_ai_quantity_draft_validation_rejects_missing_duplicate_wrong_unit_and_bad_ranges(): void
    {
        $service = app(TieredRecipeService::class);
        $targets = [['ingredient_id' => 101, 'quantity_unit' => 'g'], ['ingredient_id' => 202, 'quantity_unit' => 'ml']];
        $valid = [
            ['ingredient_id' => 101, 'unit' => 'g', 'low' => 5, 'standard' => 8, 'high' => 10],
            ['ingredient_id' => 202, 'unit' => 'ml', 'low' => 2, 'standard' => 4, 'high' => 6],
        ];
        $this->assertSame([101 => ['low' => 5.0, 'standard' => 8.0, 'high' => 10.0], 202 => ['low' => 2.0, 'standard' => 4.0, 'high' => 6.0]], $service->validateAiQuantityDraft($valid, $targets));

        $invalidDrafts = [
            [$valid[0]],
            [$valid[0], $valid[0]],
            [$valid[0], ['ingredient_id' => 303, 'unit' => 'ml', 'low' => 1, 'standard' => 2, 'high' => 3]],
            [$valid[0], [...$valid[1], 'unit' => 'g']],
            [$valid[0], [...$valid[1], 'low' => 9, 'standard' => 8]],
            [$valid[0], [...$valid[1], 'high' => 100000000]],
            [$valid[0], [...$valid[1], 'standard' => 0]],
        ];
        foreach ($invalidDrafts as $draft) {
            try {
                $service->validateAiQuantityDraft($draft, $targets);
                $this->fail('Invalid AI quantity suggestions must fall back to manual entry.');
            } catch (\Illuminate\Validation\ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_confirmed_recipe_quantities_do_not_change_when_catalog_cost_changes(): void
    {
        $dish = $this->dish();
        $ingredient = $this->ingredient('Gạo', 'Rice');
        DishRecipeMeasurement::create([
            'dish_id' => $dish->dish_id, 'ingredient_id' => $ingredient->ingredient_id,
            'quantity_unit' => 'g', 'quantity_low' => 80, 'quantity_standard' => 100, 'quantity_high' => 120,
            'is_variable' => true,
        ]);

        $ingredient->update(['cost_per_unit' => 9999]);

        $this->assertSame(100.0, (float) DishRecipeMeasurement::where('dish_id', $dish->dish_id)->value('quantity_standard'));
    }

    public function test_recipe_preview_timeout_returns_clear_manual_entry_fallback_without_saving(): void
    {
        config(['services.gemini.api_key_admin' => 'test-key', 'services.gemini.api_key_user' => 'test-key', 'services.gemini.retry_delays' => [0]]);
        Http::preventStrayRequests();
        $dish = $this->dish();
        $ingredient = $this->ingredient('Thịt bò', 'Beef');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()->push([], 503)->push([], 503)]);

        $this->postJson('/api/admin/dishes/preview-tiered-recipe', [
            'dish_id' => $dish->dish_id, 'type_id' => $dish->type_id,
            'dish_name' => 'Bò kho', 'language' => 'vi',
            'ingredients' => [['ingredient_id' => $ingredient->ingredient_id, 'name' => 'Thịt bò']],
        ])->assertOk()
            ->assertJsonPath('draft', true)
            ->assertJsonPath('recipe_status', 'manual_required')
            ->assertJsonPath('quantity_suggestions_status', 'manual_required')
            ->assertJsonPath('recipe_instructions', '')
            ->assertJsonPath('quantity_suggestions', []);

        $this->assertDatabaseCount('dish_recipe_measurements', 0);
        Http::assertSentCount(2);
    }

    public function test_gemini_ingredient_analysis_recovers_from_503_and_parses_wrapped_json(): void
    {
        config(['services.gemini.api_key_admin' => 'test-key', 'services.gemini.api_key_user' => 'test-key', 'services.gemini.retry_delays' => [0]]);
        Http::preventStrayRequests();
        $json = [
            'source_language' => 'vi', 'name_valid' => true, 'name_spelling_valid' => true,
            'canonical_name' => 'Hủ tiếu', 'is_valid' => true,
            'name_core_ingredients' => [['name' => 'Hủ tiếu', 'ingredient_id' => null, 'role' => 'required_fixed']],
            'image_observed_ingredients' => [],
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()->push([], 503)->push(['candidates' => [['content' => ['parts' => [['text' => "```json\n" . json_encode($json) . "\n```"]]]]]])]);
        $file = UploadedFile::fake()->create('dish.jpg', 1, 'image/jpeg');
        $result = app(GeminiChatbotService::class)->analyzeDishIngredients('Hủ tiếu', $file, 'vi');
        $this->assertTrue($result['valid']);
        $this->assertNotEmpty($result['ingredients']);
        Http::assertSentCount(2);
    }

    public function test_recipe_draft_accepts_pending_ingredient_and_keeps_live_recipe_unchanged(): void
    {
        $dish = $this->dish();
        $dish->update(['is_active' => false]);
        $pending = Ingredient::create(['ingredient_key' => 'pending-herb', 'ingredient_name' => 'Herb', 'ingredient_name_vi' => 'Rau thơm', 'aliases' => [], 'is_active' => false, 'stock_kind' => 'solid', 'quantity_unit' => null, 'approval_status' => 'pending']);
        $this->postJson('/api/admin/dish-recipe-drafts', [
            'dish_id' => $dish->dish_id, 'dish_name' => 'Bò kho', 'dish_name_en' => 'Vietnamese beef stew',
            'type_id' => $dish->type_id, 'price' => 30000, 'instructions' => 'Nấu rau thơm.', 'instructions_en' => 'Cook the herbs.',
            'ingredients_text' => 'Rau thơm', 'ingredients_text_en' => 'Herbs',
            'ingredients' => [['ingredient_id' => $pending->ingredient_id, 'role' => 'optional', 'quantities' => ['unit' => 'g', 'low' => 1, 'standard' => 1, 'high' => 1]]],
        ])->assertCreated()->assertJsonPath('status', 'draft');
        $this->getJson('/api/admin/dishes/' . $dish->dish_id . '/recipe-drafts/latest')
            ->assertOk()->assertJsonPath('data.snapshot.ingredients.0.approval_status', 'pending')
            ->assertJsonPath('data.snapshot.ingredients.0.quantity_unit', null)
            ->assertJsonPath('data.snapshot.ingredients.0.preparation_basis', null);
        $this->assertFalse($dish->fresh()->is_active);
        $this->assertSame('Nạm bò', $dish->fresh()->ingredients);
        $this->assertDatabaseHas('dish_recipe_versions', ['dish_id' => $dish->dish_id, 'version' => 1, 'status' => 'draft']);
        try {
            \App\Models\DishRecipeVersion::where('dish_id', $dish->dish_id)->firstOrFail()->update(['snapshot' => ['ingredients' => []]]);
            $this->fail('Recipe snapshots must be immutable after creation.');
        } catch (\LogicException) {
            $this->assertSame((int) $pending->ingredient_id, (int) \App\Models\DishRecipeVersion::where('dish_id', $dish->dish_id)->firstOrFail()->snapshot['ingredients'][0]['ingredient_id']);
        }
    }

    public function test_publish_rejects_pending_ingredient_then_publishes_new_version_after_approval(): void
    {
        $dish = $this->dish();
        $dish->update(['is_active' => false]);
        $ingredient = $this->ingredient('Rau thơm', 'Herbs', false);
        $ingredient->update(['approval_status' => 'pending']);
        $this->mock(GeminiChatbotService::class, function ($mock) {
            $mock->shouldReceive('detectsInappropriateName')->andReturn(false);
            $mock->shouldReceive('validateDishContentLanguage')->andReturn([true]);
            $mock->shouldReceive('validateRecipeQuality')->andReturn(['appropriate' => true, 'meaningful' => true]);
            $mock->shouldReceive('analyzeDishIngredients')->andReturn(['valid' => true]);
        });
        $ingredient->update(['quantity_category' => 'protein', 'quantity_step' => 5]);
        $payload = ['dish_id' => $dish->dish_id, 'dish_name' => 'Bò kho', 'dish_name_en' => 'Vietnamese beef stew', 'ingredients_text' => 'Rau thơm', 'ingredients_text_en' => 'Herbs', 'instructions' => 'Sơ chế rau.', 'instructions_en' => 'Prepare herbs.', 'type_id' => $dish->type_id,
            'price' => 30000, 'ingredients' => [['ingredient_id' => $ingredient->ingredient_id, 'role' => 'required_replaceable', 'quantities' => ['unit' => 'g', 'low' => 5, 'standard' => 10, 'high' => 15]]]];
        $payload['price_profile'] = ['price_group' => 'medium', 'prices' => ['low' => 25000, 'standard' => 30000, 'high' => 40000], 'minimum_gross_margin_percent' => 10, 'tax_percent_included' => 0, 'fixed_cost_per_serving' => 0];
        $payload['image'] = UploadedFile::fake()->createWithContent('dish.jpg', file_get_contents(public_path('dishes/00.jpg')));
        $this->post('/api/admin/dish-recipe-drafts', $payload, ['Accept' => 'application/json'])->assertCreated();
        $this->postJson('/api/admin/dishes/' . $dish->dish_id . '/recipe-drafts/1/publish')->assertUnprocessable();
        $this->assertSame('Nạm bò', $dish->fresh()->ingredients);
        $ingredient->update(['approval_status' => 'approved', 'quantity_unit' => 'g', 'stock_kind' => 'solid', 'is_active' => true]);
        $ingredient->update(['purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000]);
        app(\App\Services\InventoryLedgerService::class)->receivePurchase($ingredient->ingredient_id, 0.1, 'kg', 1000, null);
        $this->postJson('/api/admin/dishes/' . $dish->dish_id . '/recipe-drafts/1/publish')->assertUnprocessable()->assertJsonValidationErrors('recipe_budget');
        $ingredient->update(['cost_per_unit' => 10]); // Set the catalog planning price; a receipt alone is not a catalog price.
        $this->postJson('/api/admin/dishes/' . $dish->dish_id . '/recipe-drafts/1/publish')->assertOk()->assertJsonPath('is_active', false);
        $this->assertDatabaseHas('dish_recipe_versions', ['dish_id' => $dish->dish_id, 'version' => 1, 'status' => 'published']);
        $this->postJson('/api/admin/dishes/' . $dish->dish_id . '/toggle-status')->assertOk()->assertJsonPath('is_active', true);
        $this->assertSame('Herbs', $dish->fresh()->ingredients_en);
    }

    public function test_toggle_status_requires_published_recipe_and_valid_current_ingredients(): void
    {
        $dish = $this->dish();
        $dish->update(['is_active' => false]);
        $this->postJson('/api/admin/dishes/' . $dish->dish_id . '/toggle-status')->assertUnprocessable();
        $version = \App\Models\DishRecipeVersion::create(['dish_id' => $dish->dish_id, 'version' => 1, 'status' => 'draft', 'snapshot' => ['ingredients' => []]]);
        $this->postJson('/api/admin/dishes/' . $dish->dish_id . '/toggle-status')->assertUnprocessable();
        $version->update(['status' => 'published']);
        $ingredient = $this->ingredient('Rau thơm', 'Herbs');
        $ingredient->update(['approval_status' => 'pending']);
        \App\Models\DishIngredientRule::create(['dish_id' => $dish->dish_id, 'ingredient_id' => $ingredient->ingredient_id, 'role' => 'required_replaceable', 'slot_key' => 'test', 'sort_order' => 0]);
        \App\Models\DishRecipeMeasurement::create(['dish_id' => $dish->dish_id, 'ingredient_id' => $ingredient->ingredient_id, 'quantity_unit' => 'g', 'quantity_standard' => 10, 'is_variable' => false]);
        $this->postJson('/api/admin/dishes/' . $dish->dish_id . '/toggle-status')->assertUnprocessable();
        $ingredient->update(['approval_status' => 'approved', 'is_active' => true]);
        $ingredient->update(['purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000]);
        app(\App\Services\InventoryLedgerService::class)->receivePurchase($ingredient->ingredient_id, 0.02, 'kg', 200, null);
        $this->postJson('/api/admin/dishes/' . $dish->dish_id . '/toggle-status')->assertOk()->assertJsonPath('is_active', true);
    }

    public function test_publish_keeps_draft_inactive_when_other_creation_requirements_are_incomplete(): void
    {
        $dish = $this->dish();
        $dish->update(['is_active' => false]);
        $ingredient = $this->ingredient('Rau thơm', 'Herbs');
        $payload = ['dish_id' => $dish->dish_id, 'language' => 'vi', 'dish_name' => 'Bò kho', 'type_id' => $dish->type_id,
            'price' => 30000, 'ingredients_text' => 'Rau thơm', 'instructions' => 'Sơ chế rau.',
            'ingredients' => [['ingredient_id' => $ingredient->ingredient_id, 'role' => 'required_replaceable', 'quantities' => ['unit' => 'g', 'low' => 5, 'standard' => 10, 'high' => 15]]]];
        $this->postJson('/api/admin/dish-recipe-drafts', $payload)->assertCreated();
        $this->postJson('/api/admin/dishes/' . $dish->dish_id . '/recipe-drafts/1/publish')->assertUnprocessable();
        $this->assertFalse($dish->fresh()->is_active);
        $this->assertDatabaseHas('dish_recipe_versions', ['dish_id' => $dish->dish_id, 'version' => 1, 'status' => 'draft']);
    }

    public function test_active_dish_must_be_hidden_before_editing_and_before_republishing_a_draft(): void
    {
        $dish = $this->dish();
        $ingredient = $this->ingredient('Rau thơm', 'Herbs');
        $draftPayload = [
            'dish_id' => $dish->dish_id, 'dish_name' => 'Bò kho mới', 'dish_name_en' => 'Updated Vietnamese beef stew',
            'ingredients_text' => 'Rau thơm', 'ingredients_text_en' => 'Herbs',
            'instructions' => 'Sơ chế rau thơm.', 'instructions_en' => 'Prepare the herbs.',
            'type_id' => $dish->type_id, 'price' => 30000,
            'ingredients' => [[
                'ingredient_id' => $ingredient->ingredient_id, 'role' => 'required_fixed',
                'quantities' => ['unit' => 'g', 'low' => 5, 'standard' => 10, 'high' => 15],
            ]],
        ];

        $this->postJson('/api/admin/dishes/' . $dish->dish_id, ['dish_name' => 'Changed while active'])
            ->assertStatus(409)->assertJsonPath('code', 'active_dish_must_be_hidden');
        $this->postJson('/api/admin/dish-recipe-drafts', $draftPayload)
            ->assertStatus(409)->assertJsonPath('code', 'active_dish_must_be_hidden');
        $this->assertDatabaseCount('dish_recipe_versions', 0);
        $this->assertSame('Bò kho', $dish->fresh()->dish_name);

        $dish->update(['is_active' => false]);
        $this->postJson('/api/admin/dish-recipe-drafts', $draftPayload)->assertCreated();
        $this->assertFalse($dish->fresh()->is_active);

        $dish->update(['is_active' => true]);
        $this->postJson('/api/admin/dishes/' . $dish->dish_id . '/recipe-drafts/1/publish')
            ->assertStatus(409)->assertJsonPath('code', 'active_dish_must_be_hidden');
        $this->assertSame('Bò kho', $dish->fresh()->dish_name);
        $this->assertDatabaseHas('dish_recipe_versions', ['dish_id' => $dish->dish_id, 'version' => 1, 'status' => 'draft']);
    }
}
