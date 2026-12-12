<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\Ingredient;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\DeliveryDistanceService;
use App\Services\GeminiChatbotService;
use Database\Seeders\DishProposalsSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DishProposalLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const CLOSE_BALLOT = '/api/admin/dashboard/dish-proposal-votes/claim-winner';

    public function test_seed_loads_all_numbered_images_and_assigns_one_proposal_per_demo_customer(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 15)->setTime(12, 0));
        $originalPublic = public_path();
        $seedSource = public_path('dish_proposals_seed');
        $isolatedPublic = $this->isolatePublicPath();

        try {
            File::makeDirectory($isolatedPublic . '/dish_proposals_seed');
            foreach (File::files($seedSource) as $image) {
                File::copy($image->getPathname(), $isolatedPublic . '/dish_proposals_seed/' . $image->getFilename());
            }
            $catalog = require database_path('seeders/DishProposalSeedCatalog.php');
            foreach (array_unique(array_column($catalog, 1)) as $typeId) {
                DB::table('dish_types')->insert(['type_id' => $typeId, 'type_name' => "Type {$typeId}"]);
            }
            $names = array_map(fn ($id) => sprintf('user%03d', $id), range(1, 100));
            $names = [...$names, 'DemoVoter01', 'DemoVoter02', 'DemoVoter03', 'DemoVoter04'];
            foreach ($names as $index => $name) {
                DB::table('users')->insert([
                    'user_id' => $index < 100 ? $index + 1 : $index + 902,
                    'username' => $name,
                    'email' => "{$name}@example.test",
                    'tele_number' => sprintf('090%07d', $index + 1),
                ]);
            }

            $this->seed(DishProposalsSeeder::class);
            $rows = DB::table('dish_proposals')->where('cycle_key', '2026-11')->orderBy('image_url')->get();
            $this->assertCount(104, $rows);
            $this->assertCount(104, $rows->pluck('user_id')->unique());
            foreach ($rows as $index => $row) {
                $this->assertSame($catalog[$index][0], $row->dish_name);
                $this->assertSame($row->image_hash, hash_file('sha256', public_path($row->image_url)));
            }

            $row = $rows->first();
            $olderImage = 'dish-proposals/prior-ballot.png';
            File::put(public_path($olderImage), 'Older proposal image');
            DB::table('dish_proposals')->insert([
                'cycle_key' => '2026-10', 'user_id' => $row->user_id, 'type_id' => $row->type_id,
                'language' => 'vi', 'dish_name' => 'Previous month proposal', 'image_url' => $olderImage,
                'ingredients' => 'Test ingredient', 'recipe_instructions' => 'Test instructions.',
            ]);
            DB::table('dish_proposal_cycles')->insert([
                'cycle_key' => '2026-10', 'status' => 'empty',
                'finalized_at' => now()->subMonthNoOverflow(), 'announced_at' => now()->subMonthNoOverflow(),
            ]);
            $this->seed(DishProposalsSeeder::class);
            $this->assertFileExists(public_path($olderImage));
            $this->assertDatabaseHas('dish_proposals', ['cycle_key' => '2026-10', 'image_url' => $olderImage]);
            $row = DB::table('dish_proposals')->where('cycle_key', '2026-11')->orderBy('id')->first();
            Sanctum::actingAs(User::findOrFail($row->user_id));
            $this->postJson('/api/dish-proposals/claim')->assertOk()->assertJsonPath('tickets', 1);
            $this->postJson("/api/dish-proposals/{$row->id}/vote", ['quantity' => 1])
                ->assertOk()->assertJsonPath('tickets_remaining', 0);

            DB::table('users')->insert(['user_id' => 2000, 'username' => 'seed-admin', 'email' => 'seed-admin@example.test', 'role' => 'admin']);
            $this->travelTo(now()->endOfMonth()->setTime(22, 0));
            Sanctum::actingAs(User::findOrFail(2000));
            $this->postJson(self::CLOSE_BALLOT)->assertOk()->assertJsonPath('cycle_key', '2026-11')
                ->assertJsonPath('status', 'finalized')->assertJsonPath('top_results.0.votes', 1);
            $this->assertDatabaseHas('admin_dish_suggestions', ['cycle_key' => '2026-11', 'dish_id' => null, 'status' => 'pending']);
            $this->assertDatabaseCount('dishes', 0);
            $this->assertFileExists(public_path($row->image_url));
            $this->assertFileExists(public_path($olderImage));
        } finally {
            $this->restorePublicPath($originalPublic, $isolatedPublic);
        }
    }

    public function test_customer_proposal_uses_recipe_draft_publish_flow_and_is_orderable_in_all_three_portions(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        $originalPublic = public_path();
        $isolatedPublic = $this->isolatePublicPath();
        try {
            $type = DB::table('dish_types')->insertGetId(['type_name' => 'Lifecycle menu'], 'type_id');
            $customer = User::create([
                'username' => 'lifecycle-customer', 'email' => 'lifecycle-customer@example.test',
                'tele_number' => '0901001001',
            ]);
            $admin = User::create(['username' => 'lifecycle-admin', 'email' => 'lifecycle-admin@example.test', 'role' => 'admin']);
            $chicken = $this->protein('Thịt gà', 'Chicken', 100);
            $chicken->update(['quantity_step' => 50]);
            $pork = $this->protein('Thịt heo', 'Pork', 80);
            $chickenId = $chicken->ingredient_id;
            $porkId = $pork->ingredient_id;
            $name = 'Thịt gà hấp';
            $completedName = 'Thịt gà hấp kiểu nhà';
            $instructions = 'Hấp thịt gà đến khi chín.';
            $measurements = ['low' => 100, 'standard' => 150, 'high' => 200];
            $prices = ['low' => 25000, 'standard' => 30000, 'high' => 40000];
            $ingredients = [['ingredient_id' => $chickenId, 'name_vi' => 'Thịt gà', 'role' => 'required_replaceable']];

            $this->mock(GeminiChatbotService::class, function ($mock) use ($chickenId, $name, $completedName, $instructions, $ingredients): void {
                $mock->shouldReceive('analyzeDishIngredients')->twice()->andReturn(['valid' => true, 'ingredients' => $ingredients]);
                $mock->shouldReceive('detectsInappropriateName')->once()->andReturn(false);
                $mock->shouldReceive('validateDishContentLanguage')->with(['recipe_instructions' => ['kind' => 'recipe', 'text' => 'Hấp thịt gà theo định lượng đã chọn.']], 'vi')->once()->andReturn([true]);
                $mock->shouldReceive('validateRecipeQuality')->with('Hấp thịt gà theo định lượng đã chọn.')->once()->andReturn(['appropriate' => true, 'meaningful' => true]);
                $mock->shouldReceive('generateRecipe')->once()->with($name, ['Thịt gà'], 'vi')->andReturn($instructions);
                $mock->shouldReceive('generateRecipeDraftWithQuantities')->once()->andReturn([
                    'recipe_instructions' => 'Hấp thịt gà theo định lượng đã chọn.',
                    'quantity_suggestions' => [['ingredient_id' => $chickenId, 'unit' => 'g', 'low' => 100, 'standard' => 150, 'high' => 200]],
                ]);
                $mock->shouldReceive('validateDishContentLanguage')->once()->with([
                    'recipe_instructions' => ['kind' => 'recipe', 'text' => $instructions],
                ], 'vi')->andReturn([true]);
                $mock->shouldReceive('validateRecipeQuality')->with($instructions)->once()
                    ->andReturn(['appropriate' => true, 'meaningful' => true]);
            });
            $this->mock(DeliveryDistanceService::class, function ($mock): void {
                $mock->shouldReceive('calculateForAddress')->once()->andReturn([
                    'distance_km' => 2, 'duration_minutes' => 10, 'shipping_fee' => 15000, 'lat' => 10.77, 'lng' => 106.69,
                ]);
            });

            Sanctum::actingAs($customer);
            $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1e8AAAAASUVORK5CYII=');
            $analysis = $this->post('/api/dish-proposals/analyze', [
                'dish_name' => $name, 'language' => 'vi', 'image' => UploadedFile::fake()->createWithContent('dish.png', $image),
            ], ['Accept' => 'application/json', 'Accept-Language' => 'vi'])->assertOk()->assertJsonPath('ingredients.0.ingredient_id', $chickenId);
            $draftToken = $analysis->json('draft_token');
            $ingredientsInput = ['draft_token' => $draftToken, 'language' => 'vi', 'ingredients' => $analysis->json('ingredients')];
            $staleToken = $this->postJson('/api/dish-proposals/confirm-ingredients', $ingredientsInput)->assertOk()->json('confirmation_token');
            $confirmation = $this->postJson('/api/dish-proposals/confirm-ingredients', $ingredientsInput)
                ->assertOk()->assertJsonPath('ingredients.0.ingredient_id', $chickenId)->json('confirmation_token');
            $tokens = ['draft_token' => $draftToken, 'confirmation_token' => $confirmation];
            $this->postJson('/api/dish-proposals/preview-recipe', [...$tokens, 'confirmation_token' => $staleToken])
                ->assertUnprocessable()->assertJsonPath('code', 'proposal_draft_invalid');
            $other = User::create(['username' => 'Other draft user', 'email' => 'other-draft@gmail.com']);
            Sanctum::actingAs($other);
            $this->postJson('/api/dish-proposals/preview-recipe', $tokens)
                ->assertUnprocessable()->assertJsonPath('code', 'proposal_draft_invalid');
            Sanctum::actingAs($customer);
            $recipe = $this->postJson('/api/dish-proposals/preview-recipe', [
                ...$tokens, 'ingredient_ids' => [$porkId], 'dish_name' => 'Forced other recipe',
            ])->assertOk()->assertJsonPath('recipe_instructions', $instructions);
            $this->post('/api/dish-proposals', [
                'dish_name' => $name, 'type_id' => $type, 'language' => 'vi',
                'image' => UploadedFile::fake()->createWithContent('dish.png', $image),
                ...$tokens, 'ingredients' => 'Injected different ingredient', 'recipe_instructions' => $recipe->json('recipe_instructions'),
            ], ['Accept' => 'application/json', 'Accept-Language' => 'vi'])->assertCreated();
            $proposal = $this->getJson('/api/dish-proposals')->assertOk()
                ->assertJsonPath('proposals.0.dish_name', $name)->assertJsonPath('proposals.0.ingredients', 'Thịt gà')->assertJsonPath('can_propose', false)->json('proposals.0');
            $this->postJson('/api/dish-proposals/claim')->assertOk();
            $this->postJson("/api/dish-proposals/{$proposal['id']}/vote", ['quantity' => 1])->assertOk();

            $this->travelTo(now()->endOfMonth()->setTime(22, 0));
            DB::table('dish_proposal_cycles')->insert([
                'cycle_key' => '2026-11', 'status' => 'empty',
                'finalized_at' => now()->subMonthNoOverflow(), 'announced_at' => now()->subMonthNoOverflow(),
            ]);
            Sanctum::actingAs($admin);
            $suggestionId = $this->postJson(self::CLOSE_BALLOT)->assertOk()->assertJsonPath('status', 'finalized')
                ->assertJsonPath('top_results.0.votes', 1)->json('suggestion_id');
            $this->getJson('/api/admin/dish-suggestions')->assertOk()->assertJsonPath('data.0.id', $suggestionId)
                ->assertJsonPath('data.0.dish_id', null)
                ->assertJsonPath('data.0.ingredient_drafts.0.ingredient_id', $chickenId)
                ->assertJsonPath('data.0.ingredient_drafts.0.quantity_category', 'protein')
                ->assertJsonPath('data.0.ingredient_drafts.0.quantity_unit', 'g')
                ->assertJsonPath('data.0.ingredient_drafts.0.cost_per_unit', '100.0000');
            $imageResponse = $this->get("/api/admin/dish-suggestions/{$suggestionId}/image")->assertOk();
            $this->assertTrue($imageResponse->headers->hasCacheControlDirective('no-store'));
            $this->assertDatabaseCount('dishes', 0);
            $this->getJson('/api/admin/dishes')->assertOk()->assertJsonCount(0);
            $this->getJson('/api/dishes')->assertOk()->assertJsonCount(0);

            $confirmation = ['language' => 'vi', 'ingredients' => [[...$ingredients[0], 'quantity_category' => 'protein']]];
            $confirmed = $this->postJson('/api/admin/dishes/confirm-ingredients', $confirmation)->assertOk()
                ->assertJsonPath('ingredients.0.stock_settings_locked', true)->json('ingredients');
            $adminIngredients = [[...$confirmed[0], 'name' => 'Thịt gà']];
            $preview = $this->postJson('/api/admin/dishes/preview-tiered-recipe', [
                'dish_name' => $completedName, 'language' => 'vi', 'ingredients' => $adminIngredients,
            ])->assertOk()->assertJsonPath('quantity_suggestions_are_draft', true);
            $jpeg = File::get($originalPublic . '/dish_proposals_seed/001.jpg');
            $chicken->update(['preparation_basis' => 'input_weight', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000]);
            app(\App\Services\InventoryLedgerService::class)->receivePurchase($chickenId, 2, 'kg', 200000, $admin->user_id, 'proposal-acceptance-test');
            $snapshot = [
                'dish_name' => $completedName, 'dish_name_en' => 'Steamed Chicken',
                'language' => 'vi', 'type_id' => $type, 'price' => 30000,
                'ingredients_text' => 'Thịt gà', 'ingredients_text_en' => 'Chicken',
                'instructions' => $preview->json('recipe_instructions'),
                'instructions_en' => 'Steam chicken according to the confirmed serving amounts.',
                'ingredients' => [[
                    'ingredient_id' => $chickenId, 'role' => 'required_replaceable',
                    'name_vi' => 'Thịt gà', 'name_en' => 'Chicken', 'approval_status' => 'approved',
                    'quantities' => ['unit' => 'g', 'is_variable' => true, ...$measurements],
                ]],
                'price_profile' => ['price_group' => 'medium', 'prices' => $prices, 'minimum_gross_margin_percent' => 10, 'tax_percent_included' => 0, 'fixed_cost_per_serving' => 0],
            ];
            $draftForm = ['suggestion_id' => $suggestionId, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'image' => UploadedFile::fake()->createWithContent('dish.jpg', $jpeg)];
            $draftResponse = $this->post('/api/admin/dish-recipe-drafts', $draftForm, ['Accept' => 'application/json'])
                ->assertCreated()->assertJsonPath('status', 'draft');
            $dishId = $draftResponse->json('dish_id');
            $version = $draftResponse->json('version');
            $this->assertDatabaseHas('admin_dish_suggestions', ['id' => $suggestionId, 'dish_id' => $dishId, 'status' => 'approved']);
            $this->assertDatabaseHas('dish_recipe_versions', ['dish_id' => $dishId, 'version' => $version, 'status' => 'draft']);
            $this->assertDatabaseHas('dishes', ['dish_id' => $dishId, 'is_active' => false]);
            $this->getJson('/api/admin/dish-suggestions')->assertOk()->assertJsonCount(0, 'data');
            $this->post('/api/admin/dishes', [
                'suggestion_id' => $suggestionId, 'dish_name' => $completedName, 'type_id' => $type,
                'price' => 30000, 'language' => 'vi', 'ingredients' => $adminIngredients,
                'recipe_instructions' => $preview->json('recipe_instructions'), 'tiered_recipe' => '{}',
                'image' => UploadedFile::fake()->createWithContent('dish.jpg', $jpeg),
            ], ['Accept' => 'application/json'])->assertConflict()->assertJsonPath('code', 'suggestion_requires_recipe_draft');
            $this->postJson("/api/admin/dishes/{$dishId}/recipe-drafts/{$version}/publish")->assertOk()
                ->assertJsonPath('is_active', false);
            $this->postJson("/api/admin/dishes/{$dishId}/toggle-status")->assertOk()->assertJsonPath('is_active', true);
            $this->assertDatabaseHas('dish_recipe_versions', ['dish_id' => $dishId, 'version' => $version, 'status' => 'published']);
            $this->getJson('/api/dishes')->assertOk()->assertJsonPath('0.dish_id', $dishId);

            $this->travelTo(now()->addHours(14));
            Sanctum::actingAs($customer);
            $detail = $this->getJson("/api/dishes/{$dishId}")->assertOk()->assertJsonPath('ingredients_en', 'Chicken');
            $this->getJson('/api/dishes')->assertOk()->assertJsonPath('0.dish_id', $dishId);
            $this->assertSame($prices, array_column($detail->json('price_options'), 'price', 'key'));
            $originalOrder = $this->orderPortions($dishId);
            foreach ($originalOrder as $tier => $item) {
                $this->assertSame((float) $prices[$tier], (float) $item->unit_price);
                $this->assertSame($chickenId, $item->ingredient_quantities_snapshot[0]['ingredient_id']);
                $this->assertSame($measurements[$tier], $item->ingredient_quantities_snapshot[0]['quantity']);
            }

        } finally {
            $this->restorePublicPath($originalPublic, $isolatedPublic);
        }
    }

    private function protein(string $vi, string $en, int $cost): Ingredient
    {
        return Ingredient::create([
            'ingredient_key' => strtolower($en), 'ingredient_name' => $en, 'ingredient_name_vi' => $vi,
            'approval_status' => 'approved', 'stock_kind' => 'solid',
            'quantity_category' => 'protein', 'quantity_unit' => 'g', 'cost_per_unit' => $cost,
            'quantity_step' => 10, 'is_active' => true,
        ]);
    }

    private function orderPortions(int $dishId): Collection
    {
        $items = array_map(fn ($tier) => [
            'dish_id' => $dishId, 'quantity' => 1, 'price_tier' => $tier,
        ], ['low', 'standard', 'high']);
        $this->postJson('/api/cart/check-ingredients', ['items' => $items])->assertOk();
        $orderId = $this->postJson('/api/orders', [
            'order_type' => 'delivery', 'items' => $items, 'delivery' => ['address' => 'QA Test', 'phone' => '0901001001'],
        ])->assertCreated()->assertJsonPath('data.subtotal', 95000)->json('data.order_id');
        $this->assertDatabaseHas('deliveries', ['order_id' => $orderId, 'delivery_status' => 'waiting_payment']);
        $orderItems = OrderItem::where('order_id', $orderId)->get()->keyBy('price_tier');
        $this->assertCount(3, $orderItems);

        return $orderItems;
    }

    private function isolatePublicPath(): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dish-lifecycle-' . bin2hex(random_bytes(8));
        File::makeDirectory($path);
        File::makeDirectory($path . '/dishes');
        $this->app->usePublicPath($path);

        return $path;
    }

    private function restorePublicPath(string $original, string $isolated): void
    {
        $this->app->usePublicPath($original);
        File::deleteDirectory($isolated);
    }
}
