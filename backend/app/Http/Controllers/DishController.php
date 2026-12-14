<?php

namespace App\Http\Controllers;

use App\Exceptions\DishNameTranslationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use App\Models\Dish;
use App\Models\DishIngredientRule;
use App\Models\Ingredient;
use App\Models\IngredientReservation;
use App\Models\IngredientStock;
use App\Models\OrderItem;
use App\Services\GeminiChatbotService;
use App\Services\ContentModerationService;
use App\Services\RestaurantContentPolicy;
use App\Services\DishIngredientAvailabilityService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class DishController extends Controller
{
    public function index(Request $request, \App\Services\SellableDishService $sellableDishes)
    {
        // Chỉ công khai món active đã có phiên bản công thức được duyệt/publish.
        $dishes = $sellableDishes->publicMenuQuery(Dish::with(['priceProfile', 'type']))
            ->orderBy('dish_id', 'asc')->get();
        $this->applyPublicAvailability($dishes, $sellableDishes);

        // Số lượng tối đa mỗi món là 50 (kiểm tra theo nguyên liệu ở backend), không còn trả quantity_left.
        $result = $dishes;

        if ($request->expectsJson()) {
            $reviewStats = $this->reviewStatsForDishIds($dishes->pluck('dish_id')->all());
            $dishes->each(fn (Dish $dish) => $this->applyReviewStats($dish, $reviewStats));
            $dishes->each(fn (Dish $dish) => $this->applyPublicPriceOptions($dish));

            return response()->json($result->values());
        }

        return view('menu', ['danhSachMon' => $dishes]);
    }

    /**
     * Danh sách TẤT CẢ món ăn (kể cả đã ẩn) - chỉ dùng cho trang quản lý của admin
     */
    public function adminIndex(\App\Services\SellableDishService $sellableDishes)
    {
        $pending = DB::table('admin_dish_suggestions')->where('status', 'pending')->whereNotNull('dish_id')->select('dish_id');
        $dishes = Dish::with(['ingredientRules.ingredient', 'priceProfile', 'recipeMeasurements', 'type'])
            ->addSelect(['has_published_recipe' => \App\Models\DishRecipeVersion::query()->selectRaw('1')
                ->whereColumn('dish_id', 'dishes.dish_id')->where('status', 'published')->limit(1)])
            ->whereNotIn('dish_id', $pending)->orderBy('dish_id', 'asc')->get();
        $availability = $sellableDishes->availabilityByDishIds($dishes->pluck('dish_id')->all());
        $drafts = \App\Models\DishRecipeVersion::whereIn('dish_id', $dishes->pluck('dish_id'))
            ->where('status', 'draft')->orderByDesc('version')->get()->unique('dish_id')->keyBy('dish_id');
        $published = \App\Models\DishRecipeVersion::whereIn('dish_id', $dishes->pluck('dish_id'))
            ->where('status', 'published')->orderByDesc('version')->get()->unique('dish_id')->keyBy('dish_id');
        $dishes->each(function (Dish $dish) use ($availability, $drafts, $published): void {
            $dish->setAttribute('recipe_quantity_categories', collect($published->get($dish->dish_id)?->snapshot['ingredients'] ?? [])->pluck('quantity_category', 'ingredient_id'));
            if (!$dish->has_published_recipe && isset($drafts[$dish->dish_id])) {
                $snapshot = $drafts[$dish->dish_id]->snapshot;
                foreach (['dish_name', 'dish_name_en', 'type_id', 'price', 'image_url'] as $field) {
                    if (array_key_exists($field, $snapshot)) $dish->setAttribute($field, $snapshot[$field]);
                }
            }
            $dish->setAttribute('inventory_available', (bool) ($availability[(int) $dish->dish_id] ?? false));
        });
        return response()->json($dishes);
    }

    public function show(Request $request, $id, \App\Services\SellableDishService $sellableDishes)
    {
        $dish = Dish::with(['type', 'priceProfile'])->find($id);
        if (!$dish) {
            if ($request->expectsJson()) {
                return response()->json([
                    'code' => 'dish_not_found',
                    'message' => 'Không tìm thấy món ăn',
                ], 404);
            }
            abort(404);
        }

        if (!$dish->is_active || !$sellableDishes->isSellable((int) $dish->dish_id)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'code' => 'dish_not_found',
                    'message' => 'Không tìm thấy món ăn',
                ], 404);
            }
            abort(404);
        }

        if ($request->expectsJson()) {
            $this->applyPublicAvailability(collect([$dish]), $sellableDishes);
            $reviewStats = $this->reviewStatsForDishIds([(int) $dish->dish_id]);
            $this->applyReviewStats($dish, $reviewStats);
            $priceProfile = $dish->priceProfile;
            $dish->unsetRelation('priceProfile');
            $payload = $dish->toArray();
            $supportsTiered = (bool) ($dish->type?->supports_tiered_portions ?? true);
            $payload['price_options'] = $supportsTiered && $priceProfile ? [
                ['key' => 'low', 'price' => (int) $priceProfile->price_low],
                ['key' => 'standard', 'price' => (int) $priceProfile->price_standard],
                ['key' => 'high', 'price' => (int) $priceProfile->price_high],
            ] : [];
            $payload['supports_tiered_portions'] = $supportsTiered;
            // Không còn trả quantity_left (xem ghi chú ở index()).

            return response()->json($payload);
        }

        $allDishes = $sellableDishes->publicMenuQuery()->orderBy('dish_id', 'asc')->get();

        return view('dish-detail', [
            'mon' => $dish,
            'allDishes' => $allDishes,
        ]);
    }

    private function reviewStatsForDishIds(array $dishIds): Collection
    {
        if ($dishIds === []) {
            return collect();
        }

        return DB::table('reviews')
            ->whereIn('dish_id', $dishIds)
            ->select('dish_id')
            ->selectRaw('AVG(rating) AS review_average, COUNT(*) AS review_count')
            ->groupBy('dish_id')
            ->get()
            ->keyBy('dish_id');
    }

    private function applyReviewStats(Dish $dish, Collection $reviewStats): void
    {
        $stats = $reviewStats->get($dish->dish_id);
        $dish->setAttribute(
            'review_average',
            $stats === null ? null : round((float) $stats->review_average, 1)
        );
        $dish->setAttribute('review_count', $stats === null ? 0 : (int) $stats->review_count);
    }

    private function applyPublicAvailability(Collection $dishes, \App\Services\SellableDishService $sellableDishes): void
    {
        $availability = $sellableDishes->availabilityByDishIds($dishes->pluck('dish_id')->all());
        $dishes->each(function (Dish $dish) use ($availability): void {
            $canOrder = (bool) ($availability[(int) $dish->dish_id] ?? false);
            $dish->setAttribute('can_order', $canOrder);
            $dish->setAttribute('stock_status', $canOrder ? 'available' : 'out_of_stock');
        });
    }

    private function applyPublicPriceOptions(Dish $dish): void
    {
        $profile = $dish->priceProfile;
        $dish->loadMissing('type');
        $dish->setAttribute('supports_tiered_portions', (bool) ($dish->type?->supports_tiered_portions ?? true));
        $supportsTiered = (bool) ($dish->type?->supports_tiered_portions ?? true);
        $dish->setAttribute('price_options', $supportsTiered && $profile ? [
            ['key' => 'low', 'price' => (int) $profile->price_low],
            ['key' => 'standard', 'price' => (int) $profile->price_standard],
            ['key' => 'high', 'price' => (int) $profile->price_high],
        ] : []);
        $dish->unsetRelation('priceProfile');
    }

    private function dishTypeSupportsTieredPortions(int|string $typeId): bool
    {
        return (bool) DB::table('dish_types')->where('type_id', $typeId)->value('supports_tiered_portions');
    }

    private function validateFixedPricePayload(string $json, int|float $price, string $language = 'vi', array $ingredientIds = []): void
    {
        $payload = json_decode($json, true);
        if (!is_array($payload) || !is_array($payload['stock_quantities'] ?? []) || ($payload['mode'] ?? null) !== 'fixed' || !is_numeric($payload['price'] ?? null)
            || (float) $payload['price'] !== (float) $price || !in_array((float) $price, [15000.0, 30000.0, 40000.0], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['tiered_recipe' => $language === 'en'
                ? 'Drinks and desserts must use one fixed price: 15,000, 30,000, or 40,000 VND.'
                : 'Món Nước & chè chỉ được chọn một giá cố định: 15.000đ, 30.000đ hoặc 40.000đ.']);
        }
        $quantities = $payload['stock_quantities'];
        $expected = array_map('intval', $ingredientIds);
        $received = array_map('intval', array_keys($quantities));
        sort($expected);
        sort($received);
        if ($expected !== $received || collect($quantities)->contains(fn ($amount) => !is_numeric($amount) || !is_finite((float) $amount) || (float) $amount <= 0)) {
            throw ValidationException::withMessages(['tiered_recipe' => $language === 'en'
                ? 'Enter a positive standard-serving amount in g/ml for every ingredient.'
                : 'Nhập lượng dùng dương theo g/ml cho một khẩu phần chuẩn của mọi nguyên liệu.']);
        }
        $catalog = Ingredient::whereIn('ingredient_id',$ingredientIds)->get()->keyBy('ingredient_id');
        $rows = collect($quantities)->map(fn ($quantity,$id) => ['ingredient_id'=>(int) $id,'quantity_category'=>'fixed',
            'quantities'=>['unit'=>$catalog->get($id)?->quantity_unit,'low'=>$quantity,'standard'=>$quantity,'high'=>$quantity]])->values()->all();
        $budgetService = app(\App\Services\DishRecipeBudget::class);
        $budgetService->assertAffordable($budgetService->evaluate($rows,['price_group'=>'fixed','prices'=>['low'=>$price,'standard'=>$price,'high'=>$price],
            'minimum_gross_margin_percent'=>0,'tax_percent_included'=>0,'fixed_cost_per_serving'=>0]),$language);
    }

    private function validateTieredRecipePayload(string $json, array $ingredientIds, \App\Services\TieredRecipeService $service, string $language = 'vi', bool $editing = false): array
    {
        $payload = json_decode($json, true);
        if (!is_array($payload) || !is_array($payload['prices'] ?? null) || !is_array($payload['quantities'] ?? null) || !is_array($payload['measurements'] ?? null)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['tiered_recipe' => $language === 'en' ? 'The price and quantity data is invalid.' : 'Dữ liệu giá và định lượng không hợp lệ.']);
        }
        $input = ['pricing' => [
            'price_group' => $payload['price_group'] ?? '',
            'prices' => $payload['prices'],
            'minimum_gross_margin_percent' => $payload['minimum_gross_margin_percent'] ?? null,
            'tax_percent_included' => $payload['tax_percent_included'] ?? null,
            'fixed_cost_per_serving' => $payload['fixed_cost_per_serving'] ?? null,
        ], 'quantities' => $payload['quantities']];
        $normalized = $service->validateAndNormalize($input, $ingredientIds, $language, $editing && !isset($payload['preview_token']));
        $measurements = [];
        foreach ($normalized['quantities'] as $id => $settings) {
            $row = $payload['measurements'][$id] ?? $payload['measurements'][(string) $id] ?? null;
            if (!is_array($row)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['tiered_recipe' => $language === 'en' ? 'Staff must enter all three serving quantities for every ingredient.' : 'Nhân viên cần nhập đủ ba lượng cho mọi nguyên liệu.']);
            }
            $measurements[(int) $id] = $row;
        }
        $measured = $service->validateConfirmedServingQuantities($measurements, $normalized['quantities'], $language);
        $profile = $input['pricing'];
        $budgetService = app(\App\Services\DishRecipeBudget::class);
        $budgetRows = collect($normalized['quantities'])->map(fn ($settings,$id) => ['ingredient_id'=>$id, 'quantity_category'=>$settings['is_variable'] ? $settings['category'] : 'fixed', 'quantities'=>['unit'=>$settings['quantity_unit'], ...$measured[$id]]])->values()->all();
        $budgetService->assertAffordable($budgetService->evaluate($budgetRows,$profile),$language);
        return [
            'input' => $input, 'ingredient_ids' => $ingredientIds, 'group' => $profile['price_group'], 'prices' => $profile['prices'],
            'normalized' => $normalized['quantities'], 'measurements' => $measured,
            'preview_token' => $payload['preview_token'] ?? null,
            'margin' => (float) $profile['minimum_gross_margin_percent'], 'tax' => (float) $profile['tax_percent_included'], 'fixed_cost' => (float) $profile['fixed_cost_per_serving'],
        ];
    }

    private function tieredPreviewDigest(Request $request, array $pricing, array $settings, array $measurements, ?int $dishId): string
    {
        ksort($settings);
        ksort($measurements);
        return hash('sha256', json_encode([
            $request->user()->getAuthIdentifier(),
            $dishId,
            trim($request->input('dish_name')),
            $request->input('language'),
            $pricing['price_group'],
            (float) $pricing['minimum_gross_margin_percent'],
            (float) $pricing['tax_percent_included'],
            (float) $pricing['fixed_cost_per_serving'],
            $settings,
            $measurements,
        ], JSON_THROW_ON_ERROR));
    }

    private function assertTieredPreview(Request $request, array $config, ?Dish $dish = null): void
    {
        $token = $config['preview_token'];
        if (is_string($token)) {
            try {
                $digest = $this->tieredPreviewDigest($request, $config['input']['pricing'], $config['normalized'], $config['measurements'], $dish?->dish_id);
                if (hash_equals($digest, Crypt::decryptString($token))) {
                    return;
                }
            } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                // An invalid token is treated as an unconfirmed preview.
            }
        } elseif ($token === null && $dish && (int) $request->input('type_id') === (int) $dish->type_id) {
            $profile = $dish->priceProfile()->first();
            $stored = $dish->recipeMeasurements()->get()->keyBy('ingredient_id');
            if ($profile && $profile->price_group === $config['group']
                && (float) $profile->minimum_gross_margin_percent === $config['margin']
                && (float) $profile->tax_percent_included === $config['tax']
                && (float) $profile->fixed_cost_per_serving === $config['fixed_cost']
                && collect($config['prices'])->every(fn ($price, $tier) => (int) $profile->{"price_{$tier}"} === (int) $price)
                && $stored->count() === count($config['measurements'])
                && collect($config['measurements'])->every(function (array $tiers, int $id) use ($stored, $config): bool {
                    $row = $stored->get($id);
                    $setting = $config['normalized'][$id];
                    return $row && $row->is_variable === $setting['is_variable']
                        && (!$row->is_variable || $row->quantity_unit === $setting['quantity_unit'])
                        && collect($tiers)->every(fn ($quantity, $tier) =>
                            $quantity === ($row->{"quantity_{$tier}"} === null ? null : (float) $row->{"quantity_{$tier}"})
                        );
                })) {
                return;
            }
        }

        throw ValidationException::withMessages(['tiered_recipe' => $request->input('language') === 'en'
            ? 'The portion quantities must match the generated preview. Confirm the ingredients again.'
            : 'Định lượng phải khớp với kết quả đã sinh. Hãy xác nhận lại nguyên liệu.']);
    }

    private function dishAnalysisKey(string $name, string $language, \Illuminate\Http\UploadedFile $image): string
    {
        return 'dish-analysis:v2:' . auth()->id() . ':' . hash('sha256', json_encode([
            trim($name), $language, hash_file('sha256', $image->getRealPath()),
        ], JSON_THROW_ON_ERROR));
    }

    public function analyzeIngredients(Request $request, GeminiChatbotService $gemini)
    {
        $data = $request->validate([
            'dish_id' => 'nullable|integer|exists:dishes,dish_id',
            'type_id' => 'nullable|integer|exists:dish_types,type_id',
            'dish_name' => 'required|string|max:255',
            'language' => 'nullable|in:vi,en',
            'image' => 'nullable|required_without:dish_id|image|mimes:jpeg,png,jpg,webp|max:5120',
        ]);
        $language = $data['language'] ?? 'vi';

        try {
            $dish = isset($data['dish_id']) ? Dish::findOrFail($data['dish_id']) : null;
            $analysisDishName = trim($data['dish_name']);
            if (RestaurantContentPolicy::containsKnownAbuse($analysisDishName)) {
                return $this->dishNameInvalidResponse();
            }
            $storedDraft = $dish ? \App\Models\DishRecipeVersion::where('dish_id', $dish->dish_id)->where('status', 'draft')->latest('version')->first() : null;
            $isCreated = $dish && \App\Models\DishRecipeVersion::where('dish_id', $dish->dish_id)->where('status', 'published')->exists();
            if ($storedDraft && !$isCreated && !$request->hasFile('image')) {
                $snapshot = $storedDraft->snapshot;
                $storedDraftName = trim((string) ($snapshot[$language === 'en' ? 'dish_name_en' : 'dish_name'] ?? ''));
                if ($analysisDishName === $storedDraftName && !empty($snapshot['ingredients'])) {
                    $rows = app(\App\Services\DraftIngredientResolver::class)->resolve($snapshot['ingredients']);
                    return response()->json(['success' => true, 'language' => $language, 'ingredients' => $rows, 'source' => 'draft']);
                }
            }
            if ($isCreated) {
                $storedName = trim((string) $dish->getRawOriginal($language === 'en' ? 'dish_name_en' : 'dish_name'));
                if ($storedName === '' || $analysisDishName !== $storedName) {
                    return $this->dishNameInvalidResponse();
                }
            }
            if ($dish && !$request->hasFile('image') && $dish->ingredientRules()->exists() && trim((string) $dish->ingredients) !== '' && trim((string) $dish->recipe_instructions) !== '') {
                $sourceNames = array_map('trim', explode(',', (string) ($language === 'en' ? $dish->ingredients_en : $dish->ingredients)));
                $measurements = $dish->recipeMeasurements()->get()->keyBy('ingredient_id');
                $publishedRecipe = \App\Models\DishRecipeVersion::where('dish_id', $dish->dish_id)->where('status', 'published')->latest('version')->first();
                $savedCategories = collect($publishedRecipe?->snapshot['ingredients'] ?? [])->pluck('quantity_category', 'ingredient_id');
                $ingredients = $dish->ingredientRules()->with(['ingredient' => fn ($query) => $query->withExists('dishRules')])->orderBy('sort_order')->get()->values()->map(function ($rule, $index) use ($language, $sourceNames, $measurements, $savedCategories) {
                    $name = $sourceNames[$index] ?? $this->canonicalIngredientName($rule->ingredient, $language);
                    $measurement = $measurements->get((int) $rule->ingredient_id);
                    return ['ingredient_id' => (int) $rule->ingredient_id, 'name' => $name,
                        'name_vi' => $rule->ingredient->ingredient_name_vi, 'name_en' => $rule->ingredient->ingredient_name,
                        $language === 'en' ? 'name_en' : 'name_vi' => $name, 'role' => $rule->role,
                        ...$this->stockQuantityFields($rule->ingredient),
                        'quantity_category' => $savedCategories[$rule->ingredient_id] ?? ($measurement ? ($measurement->is_variable ? ($rule->ingredient->quantity_category !== 'fixed' ? $rule->ingredient->quantity_category : 'other') : 'fixed') : $rule->ingredient->quantity_category),
                        'minimum_quantity' => $measurement?->minimum_quantity, 'maximum_quantity' => $measurement?->maximum_quantity,
                        'fixed_stock_quantity' => $measurement?->quantity_unit === $rule->ingredient->quantity_unit ? $measurement?->quantity_standard : null];
                });
                return response()->json(['success' => true, 'language' => $language, 'ingredients' => $ingredients, 'source' => 'stored']);
            }
            $image = $request->file('image');
            if (!$image && $dish) {
                $imagePath = public_path('dishes/' . basename((string) ($storedDraft?->snapshot['image_url'] ?? $dish->getRawOriginal('image_url'))));
                if (!is_file($imagePath)) {
                    throw new \RuntimeException('The current dish image is missing.');
                }
                $image = new \Illuminate\Http\UploadedFile(
                    $imagePath,
                    basename($imagePath),
                    mime_content_type($imagePath) ?: 'image/jpeg',
                    null,
                    true
                );
            }

            $catalogIngredients = Ingredient::query()->where('approval_status', 'approved')->withExists(['dishRules', 'stocks'])
                ->where(function ($query): void {
                    $query->where('is_active', true)
                        ->orWhereHas('stocks')
                        ->orWhereHas('dishRules');
                })
                ->orderBy('ingredient_id')
                ->get();
            $pantryIngredients = $catalogIngredients->map(fn (Ingredient $ingredient): array => [
                    'ingredient_id' => (int) $ingredient->ingredient_id,
                    'name_en' => $this->canonicalIngredientName($ingredient, 'en'),
                    'name_vi' => $this->canonicalIngredientName($ingredient, 'vi'),
                    'aliases' => $ingredient->aliases ?? [],
                    'quantity_category' => ($ingredient->quantity_unit || $ingredient->cost_per_unit) ? $ingredient->quantity_category : null,
                    'quantity_unit' => $ingredient->quantity_unit, 'cost_per_unit' => $ingredient->cost_per_unit,
                ])
                ->all();

            $analysis = app(\App\Services\DishAiDraftCache::class)->remember('analysis', [
                $analysisDishName, $language, hash_file('sha256', $image->getRealPath()),
            ], fn () => $gemini->analyzeDishIngredients($analysisDishName, $image, $language, $pantryIngredients));
            if (!$analysis['valid']) {
                if (($analysis['reason'] ?? null) === 'dish_name_invalid') {
                    return $this->dishNameInvalidResponse();
                }
                return response()->json([
                    'success' => false,
                    'code' => 'dish_input_rejected',
                    'message' => 'Hình ảnh không phù hợp. Vui lòng chọn hình khác',
                ], 422);
            }

            $catalogById = $catalogIngredients->keyBy('ingredient_id');
            $nameField = $language === 'en' ? 'name_en' : 'name_vi';
            $ingredients = collect($analysis['ingredients'])->map(function (array $row) use ($catalogIngredients, $catalogById, $nameField, $language): array {
                $catalog = $catalogById->get((int) ($row['ingredient_id'] ?? 0))
                    ?? $this->findIngredientByName($catalogIngredients, $row[$nameField]);
                if ($catalog) {
                    $row = [
                        ...$row,
                        'ingredient_id' => (int) $catalog->ingredient_id,
                        'name_vi' => $catalog->ingredient_name_vi,
                        'name_en' => $catalog->ingredient_name,
                        $nameField => $this->canonicalIngredientName($catalog, $language) ?? $row[$nameField],
                        ...$this->stockQuantityFields($catalog, $row['quantity_category'] ?? null),
                    ];
                }
                cache()->put($this->ingredientReviewKey($row[$nameField], $language, $row['ingredient_id'] ?? null), true, now()->addMinutes(30));
                return $row;
            })->all();

            if (!$dish) {
                cache()->put($this->dishAnalysisKey($analysisDishName, $language, $image), true, now()->addMinutes(30));
            }

            return response()->json([
                'success' => true,
                'language' => $language,
                'ingredients' => $ingredients,
            ]);
        } catch (\Illuminate\Http\Client\ConnectionException|\Illuminate\Http\Client\RequestException|\RuntimeException $exception) {
            report($exception);
            return response()->json([
                'code' => 'ingredient_analysis_unavailable',
                'message' => 'Chưa thể nhận diện nguyên liệu lúc này. Vui lòng thử lại.',
            ], 503);
        }
    }

    public function confirmIngredients(Request $request)
    {
        $language = $request->input('language') === 'en' ? 'en' : 'vi';
        $nameField = $language === 'en' ? 'name_en' : 'name_vi';
        try {
            $data = $request->validate([
                'dish_id' => 'nullable|integer|exists:dishes,dish_id',
                'language' => 'nullable|in:vi,en',
                'ingredients' => 'required|array|min:1|max:40',
                'ingredients.*.ingredient_id' => 'nullable|integer|exists:ingredients,ingredient_id',
                'ingredients.*.name' => 'nullable|string|max:255',
                "ingredients.*.{$nameField}" => 'required|string|max:255',
                'ingredients.*.role' => 'required|in:required_replaceable,required_fixed,optional',
                'ingredients.*.quantity_category' => 'nullable|in:fixed,starch,protein,mushroom,other',
                'ingredients.*.cost_per_unit' => 'nullable|numeric|min:0',
            ]);
            $this->validateContentLanguage(
                $data['ingredients'], $nameField, $language, null,
                isset($data['dish_id']) ? Dish::find($data['dish_id']) : null
            );
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $errors = $exception->errors();
            if (!collect(array_keys($errors))->contains(
                fn (string $field): bool => str_starts_with($field, 'ingredients')
            )) {
                throw $exception;
            }

            return response()->json([
                'message' => $exception->getMessage(),
                'errors' => $errors,
                'code' => 'ingredient_list_invalid',
            ], $exception->status);
        }

        $confirmed = DB::transaction(function () use ($data, $language, $nameField): array {
            $catalog = Ingredient::query()->withExists(['dishRules', 'stocks'])->get();
            $resolved = [];
            foreach ($data['ingredients'] as $item) {
                $sourceName = trim($item[$nameField]);
                $match = isset($item['ingredient_id'])
                    ? $catalog->first(fn (Ingredient $ingredient): bool =>
                        (int) $ingredient->ingredient_id === (int) $item['ingredient_id']
                    )
                    : $this->findIngredientByName($catalog, $sourceName);

                if (!$match) {
                    // Unrecognized ingredients belong to the draft, never to the stock catalog.
                    $key = 'draft_' . IngredientStock::keyFor($sourceName);
                    $resolved[$key] = [
                        'ingredient_id' => null, 'name' => $sourceName, $nameField => $sourceName,
                        'role' => $item['role'], 'created_in_confirmation' => false,
                        'approval_status' => 'pending', 'stock_settings_locked' => false,
                        'quantity_category' => $item['quantity_category'] ?? 'fixed',
                        'quantity_unit' => null, 'stock_quantity_unit' => null,
                    ];
                    continue;
                }

                $id = (int) $match->ingredient_id;
                if (isset($resolved[$id])) {
                    if ($this->rolePriority($item['role']) > $this->rolePriority($resolved[$id]['role'])) {
                        $resolved[$id]['role'] = $item['role'];
                    }
                    continue;
                }
                $resolved[$id] = [
                    'ingredient_id' => $id,
                    'name_vi' => $match->ingredient_name_vi,
                    'name_en' => $match->ingredient_name,
                    $nameField => $this->canonicalIngredientName($match, $language) ?: $sourceName,
                    'name' => $sourceName,
                    'role' => $item['role'],
                    'created_in_confirmation' => false,
                    ...$this->stockQuantityFields($match, $item['quantity_category'] ?? 'fixed'),
                ];
            }

            return array_values($resolved);
        });

        return response()->json(['success' => true, 'ingredients' => $confirmed]);
    }

    public function proposalIngredientDrafts(string $names, string $language, Collection $catalog): array
    {
        $nameField = $language === 'en' ? 'name_en' : 'name_vi';
        return collect(explode(',', $names))->map(fn (string $name) => trim($name))->filter(fn (string $name) => $name !== '')
            ->map(function (string $name) use ($catalog, $nameField): array {
                $draft = [$nameField => $name, 'role' => 'required_replaceable'];
                $ingredient = $this->findIngredientByName($catalog, $name);
                return $ingredient ? [
                    ...$draft,
                    'ingredient_id' => (int) $ingredient->ingredient_id,
                    ...$this->stockQuantityFields($ingredient),
                ] : $draft;
            })->values()->all();
    }

    private function findIngredientByName(Collection $catalog, string $name): ?Ingredient
    {
        $normalized = $this->normalizeIngredientName($name);
        return $catalog->first(function (Ingredient $ingredient) use ($normalized): bool {
            foreach ([$ingredient->ingredient_name_vi, $ingredient->ingredient_name, ...($ingredient->aliases ?? [])] as $candidate) {
                if ($candidate && $this->normalizeIngredientName((string) $candidate) === $normalized) {
                    return true;
                }
            }
            return false;
        });
    }

    private function stockQuantityFields(Ingredient $ingredient, ?string $suggestedCategory = null): array
    {
        $locked = $ingredient->hasStockSettings();
        return [
            'stock_settings_locked' => $locked,
            'approval_status' => $ingredient->approval_status,
            'stock_kind' => $ingredient->stock_kind,
            'quantity_category' => $suggestedCategory ?? $ingredient->quantity_category,
            'quantity_unit' => $ingredient->quantity_unit,
            'stock_quantity_unit' => $ingredient->quantity_unit,
            'cost_per_unit' => $ingredient->cost_per_unit,
            'quantity_step' => $ingredient->quantity_step ?? ($locked ? 1 : null),
        ];
    }

    private function assertIngredientsApprovedForRecipe(Collection $ingredients, string $language): void
    {
        $invalid = $ingredients->filter(fn (Ingredient $ingredient) => $ingredient->is_discontinued || $ingredient->approval_status !== 'approved'
            || !in_array($ingredient->quantity_unit, ['g', 'ml'], true));
        if ($invalid->isEmpty()) return;
        $names = $invalid->map(fn (Ingredient $ingredient) => $language === 'en'
            ? ($ingredient->ingredient_name ?: $ingredient->ingredient_key)
            : ($ingredient->ingredient_name_vi ?: $ingredient->ingredient_name ?: $ingredient->ingredient_key))->values()->all();
        throw ValidationException::withMessages(['ingredients' => [$language === 'en'
            ? 'Ingredients must be approved with a standard g/ml unit before they can be used in a dish recipe: ' . implode(', ', $names)
            : 'Nguyên liệu cần được duyệt đơn vị chuẩn g/ml trước khi dùng trong công thức món: ' . implode(', ', $names)]]);
    }

    public function discardConfirmedIngredients(Request $request)
    {
        $data = $request->validate([
            'ingredient_ids' => 'required|array|max:40',
            'ingredient_ids.*' => 'integer|distinct',
        ]);
        return response()->json(['success' => true, 'deleted_count' => 0]);
    }

    public function previewDishRecipe(Request $request, GeminiChatbotService $gemini)
    {
        $data = $request->validate([
            'dish_id' => 'nullable|integer|exists:dishes,dish_id',
            'dish_name' => 'required|string|max:255',
            'language' => 'nullable|in:vi,en',
            'ingredient_ids' => 'required|array|min:1|max:40',
            'ingredient_ids.*' => 'integer|distinct',
            'ingredient_names' => 'nullable|array|max:40',
            'ingredient_names.*.ingredient_id' => 'required_with:ingredient_names|integer|distinct',
            'ingredient_names.*.name' => 'required_with:ingredient_names|string|max:255',
        ]);
        $language = $data['language'] ?? 'vi';
        $ingredients = Ingredient::query()
            ->whereIn('ingredient_id', $data['ingredient_ids'])
            ->orderBy('ingredient_id')->get();
        if ($ingredients->count() !== count($data['ingredient_ids'])) {
            return response()->json([
                'code' => 'ingredient_list_invalid',
                'message' => 'Danh sách nguyên liệu không hợp lệ.',
            ], 422);
        }
        $submittedNames = collect($data['ingredient_names'] ?? [])
            ->keyBy(fn (array $item): int => (int) $item['ingredient_id']);
        if ($submittedNames->isNotEmpty() && $submittedNames->keys()->diff($ingredients->pluck('ingredient_id'))->isNotEmpty()) {
            return response()->json([
                'code' => 'ingredient_names_mismatch',
                'message' => 'Tên nguyên liệu không khớp với danh sách đã chọn.',
            ], 422);
        }
        $ingredientNames = $ingredients->map(fn (Ingredient $ingredient): string =>
            trim((string) ($submittedNames->get((int) $ingredient->ingredient_id)['name'] ?? $this->canonicalIngredientName($ingredient, $language) ?? $ingredient->ingredient_name))
        );

        $dish = isset($data['dish_id']) ? Dish::findOrFail($data['dish_id']) : null;
        $storedIds = $dish?->ingredientRules()->orderBy('sort_order')->pluck('ingredient_id')->map(fn ($id) => (int) $id)->all() ?? [];
        $storedNames = $dish ? array_map('trim', explode(',', (string) ($language === 'en' ? $dish->ingredients_en : $dish->ingredients))) : [];
        $submittedIds = array_map('intval', $data['ingredient_ids']);
        $namesUnchanged = collect($submittedIds)->every(fn ($id) =>
            !isset($submittedNames[$id]) || trim($submittedNames[$id]['name']) === ($storedNames[array_search($id, $storedIds, true)] ?? null)
        );
        $sameIds = count($storedIds) === count($submittedIds) && !array_diff($storedIds, $submittedIds);
        $storedRecipe = $dish ? ($language === 'en' ? $dish->recipe_instructions_en : $dish->recipe_instructions) : null;
        if ($dish && $sameIds && $namesUnchanged && trim((string) $storedRecipe) !== '') {
            return response()->json(['success' => true, 'ingredients' => $ingredients, 'recipe_instructions' => $storedRecipe, 'source' => 'stored']);
        }

        try {
            $recipe = $gemini->generateRecipe(
                trim($data['dish_name']),
                $ingredientNames->all(),
                $language
            );
        } catch (\Illuminate\Http\Client\ConnectionException|\Illuminate\Http\Client\RequestException|\RuntimeException $exception) {
            report($exception);
            return response()->json([
                'code' => 'recipe_preview_unavailable',
                'message' => 'Chưa thể tạo công thức lúc này. Vui lòng thử lại.',
            ], 503);
        }

        return response()->json([
            'success' => true,
            'ingredients' => $ingredients->map(function (Ingredient $ingredient, int $index) use ($language, $ingredientNames): array {
                $nameField = $language === 'en' ? 'name_en' : 'name_vi';
                return [
                    'ingredient_id' => (int) $ingredient->ingredient_id,
                    $nameField => $ingredientNames[$index],
                ];
            })->values(),
            'recipe_instructions' => $recipe,
        ]);
    }

    public function checkRecipeBudget(Request $request)
    {
        $data = $request->validate(['ingredients'=>'required|array|max:40','pricing'=>'nullable|array']);
        return response()->json(app(\App\Services\DishRecipeBudget::class)->evaluate($data['ingredients'], $data['pricing'] ?? []));
    }

    public function previewTieredDishRecipe(Request $request, GeminiChatbotService $gemini)
    {
        $data = $request->validate([
            'pricing' => 'nullable|array',
            'type_id' => 'nullable|integer|exists:dish_types,type_id',
            'dish_id' => 'nullable|integer|exists:dishes,dish_id',
            'dish_name' => 'required|string|max:255', 'language' => 'required|in:vi,en',
            'ingredients' => 'required|array|min:1|max:40', 'ingredients.*.ingredient_id' => 'required|integer|distinct|exists:ingredients,ingredient_id',
            'ingredients.*.name' => 'required|string|max:255',
            'ingredients.*.quantity_category' => 'nullable|in:fixed,starch,protein,mushroom,other',
        ]);
        $language = $data['language'];
        $selectedCategories = collect($data['ingredients'])->keyBy('ingredient_id');
        $ids = collect($data['ingredients'])->pluck('ingredient_id')->map(fn ($id) => (int) $id)->all();
        $catalog = Ingredient::whereIn('ingredient_id', $ids)->orderBy('ingredient_id')->get()->keyBy('ingredient_id');
        if ($catalog->count() !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['ingredients' => $language === 'en' ? 'Some ingredients are not in the catalog.' : 'Một số nguyên liệu không có trong danh mục.']);
        }
        $recipeIngredients = collect($ids)->map(function (int $id) use ($catalog, $language): array {
            $ingredient = $catalog->get($id);
            return [
                'ingredient_id' => $id,
                'name' => trim((string) ($language === 'en' ? ($ingredient->ingredient_name ?: $ingredient->ingredient_name_vi) : ($ingredient->ingredient_name_vi ?: $ingredient->ingredient_name))),
            ];
        })->all();
        $typeId = $data['type_id'] ?? (!empty($data['dish_id']) ? Dish::whereKey($data['dish_id'])->value('type_id') : null);
        $supportsTiers = $typeId === null || (bool) DB::table('dish_types')->where('type_id', $typeId)->value('supports_tiered_portions');
        $approvedIngredients = collect($ids)->map(function (int $id) use ($catalog, $language, $supportsTiers, $selectedCategories): ?array {
            $ingredient = $catalog->get($id);
            if ($ingredient->is_discontinued || $ingredient->approval_status !== 'approved' || !in_array($ingredient->quantity_unit, ['g', 'ml'], true)) return null;
            return [
                'ingredient_id' => $id,
                'name' => trim((string) ($language === 'en' ? ($ingredient->ingredient_name ?: $ingredient->ingredient_name_vi) : ($ingredient->ingredient_name_vi ?: $ingredient->ingredient_name))),
                'quantity_unit' => $ingredient->quantity_unit,
                'cost_per_unit' => $ingredient->cost_per_unit,
                'preparation_basis' => $ingredient->preparation_basis, 'yield_percent' => $ingredient->yield_percent,
                'portion_rule' => !$supportsTiers || ($selectedCategories[$id]['quantity_category'] ?? $ingredient->quantity_category) === 'fixed' ? 'fixed' : 'variable',
            ];
        })->filter()->values()->all();

        $pricing = $data['pricing'] ?? [];
        app(\App\Services\DishRecipeBudget::class)->evaluate([], $pricing);
        $recipe = null;
        $rawSuggestions = null;
        try {
            $draft = app(\App\Services\DishAiDraftCache::class)->remember('recipe-quantities', [
                trim($data['dish_name']), $language, collect($recipeIngredients)->sortBy('ingredient_id')->values()->all(),
                collect($approvedIngredients)->sortBy('ingredient_id')->values()->all(), $pricing, 'budget-v2',
            ], fn () => $gemini->generateRecipeDraftWithQuantities(trim($data['dish_name']), $recipeIngredients, $approvedIngredients, $language, $pricing));
            $recipe = $draft['recipe_instructions'];
            $rawSuggestions = $draft['quantity_suggestions'];
        } catch (\Illuminate\Http\Client\ConnectionException|\Illuminate\Http\Client\RequestException|\RuntimeException $exception) {
            report($exception);
        }

        $quantitySuggestions = [];
        $quantityStatus = 'manual_required';
        $quantityMessage = $language === 'en'
            ? 'AI quantity suggestions are unavailable or incomplete. Enter the confirmed g/ml amounts manually.'
            : 'AI chưa đề xuất đủ lượng. Hãy tự nhập và xác nhận định lượng g/ml.';
        if ($recipe !== null && $approvedIngredients) {
            try {
                $quantitySuggestions = app(\App\Services\TieredRecipeService::class)
                    ->validateAiQuantityDraft(is_array($rawSuggestions) ? $rawSuggestions : [], $approvedIngredients, $language);
                $quantityStatus = 'draft_suggestions';
                $quantityMessage = $language === 'en'
                    ? 'AI amounts are unconfirmed draft suggestions. Review and confirm every serving size before saving.'
                    : 'Lượng AI chỉ là gợi ý nháp chưa xác nhận. Hãy rà soát và xác nhận từng cỡ khẩu phần trước khi lưu.';
            } catch (ValidationException $exception) {
                // Keep usable recipe text while making missing/invalid amounts a clear manual-entry fallback.
            }
        } elseif ($recipe !== null) {
            $quantityMessage = $language === 'en'
                ? 'No approved g/ml ingredients are available for quantity suggestions. Enter amounts after the catalog is approved.'
                : 'Chưa có nguyên liệu được duyệt đơn vị g/ml để gợi ý lượng. Hãy nhập lượng sau khi danh mục được duyệt.';
        }

        $budgetReport = app(\App\Services\DishRecipeBudget::class)->evaluate(collect($approvedIngredients)->map(fn ($row) => [...$row, 'quantity_category' => $row['portion_rule'] === 'fixed' ? 'fixed' : 'other', 'quantities' => ['unit'=>$row['quantity_unit'], ...($quantitySuggestions[$row['ingredient_id']] ?? [])]])->all(), $pricing);
        return response()->json([
            'success' => true, 'draft' => true,
            'recipe_instructions' => $recipe ?? '',
            'recipe_status' => $recipe === null ? 'manual_required' : 'draft',
            'budget_report' => $budgetReport,
            'budget_error' => app(\App\Services\DishRecipeBudget::class)->exceededMessage($budgetReport,$language),
            'quantity_suggestions' => $quantitySuggestions,
            'quantity_suggestions_status' => $quantityStatus,
            'quantity_suggestions_are_draft' => true,
            'quantity_message' => $recipe === null
                ? ($language === 'en' ? 'AI is unavailable. You can still enter the recipe instructions and quantities manually.' : 'AI hiện không khả dụng. Bạn vẫn có thể nhập công thức và định lượng thủ công.')
                : $quantityMessage,
        ]);
    }

    public function addDish(Request $request, GeminiChatbotService $gemini, \App\Services\TieredRecipeService $tieredService)
    {
        $validated = $request->validate([
            'suggestion_id' => 'nullable|integer|min:1',
            'dish_name' => 'required|string|max:255',
            'type_id' => 'required|exists:dish_types,type_id',
            'price' => 'required|numeric|min:0',
            'language' => 'required|in:vi,en',
            'ingredients' => 'required|array|min:1|max:40',
            'ingredients.*.ingredient_id' => 'required|integer|distinct',
            'ingredients.*.name' => 'required|string|max:255',
            'ingredients.*.role' => 'required|in:required_replaceable,required_fixed,optional',
            'recipe_instructions' => 'nullable|string',
            'recipe_instructions_vi' => 'nullable|string',
            'recipe_instructions_en' => 'nullable|string',
            'tiered_recipe' => 'required|string',
            'image' => 'required|image|mimes:jpeg,jpg|max:5120',
        ]);

        if (!empty($validated['suggestion_id'])) {
            return response()->json([
                'code' => 'suggestion_requires_recipe_draft',
                'message' => $validated['language'] === 'en'
                    ? 'Save this winning dish as a recipe draft, then publish it after review.'
                    : 'Hãy lưu món trúng giải thành bản nháp công thức, sau đó duyệt bán khi đã kiểm tra.',
            ], 409);
        }

        if (RestaurantContentPolicy::containsKnownAbuse($validated['dish_name'])) {
            return $this->dishNameInvalidResponse();
        }
        $selected = collect($validated['ingredients'])->keyBy(fn (array $item) => (int) $item['ingredient_id']);
        $ingredients = Ingredient::query()
            ->whereIn('ingredient_id', $selected->keys())
            ->orderBy('ingredient_id')->get();
        if ($ingredients->count() !== $selected->count()) {
            return response()->json([
                'code' => 'ingredient_list_invalid',
                'message' => 'Danh sách nguyên liệu không hợp lệ.',
            ], 422);
        }
        $this->assertIngredientsApprovedForRecipe($ingredients, $validated['language']);
        $fixedPriceDish = !$this->dishTypeSupportsTieredPortions($validated['type_id']);
        if ($fixedPriceDish) {
            $this->validateFixedPricePayload($validated['tiered_recipe'], $validated['price'], $validated['language'], $selected->keys()->map(fn ($id) => (int) $id)->all());
            $image = $request->file('image');
            if (!cache()->has($this->dishAnalysisKey($validated['dish_name'], $validated['language'], $image))) {
                $request->merge(['dish_id' => null]);
                $analysis = $this->analyzeIngredients($request, $gemini);
                if (!$analysis->isSuccessful()) {
                    return $analysis;
                }
            }
            $tieredConfig = null;
        } else {
            $tieredConfig = $this->validateTieredRecipePayload($validated['tiered_recipe'], $selected->keys()->map(fn ($id) => (int) $id)->all(), $tieredService, $validated['language']);
            if ((float) $validated['price'] !== (float) $tieredConfig['prices']['standard']) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'price' => 'Giá món phải khớp với giá khẩu phần vừa.',
                ]);
            }
            if (!cache()->has($this->dishAnalysisKey($validated['dish_name'], $validated['language'], $request->file('image')))) {
                app(ContentModerationService::class)->requireAppropriateName($validated['dish_name'], 'dish_name', $validated['language']);
            }
        }

        $language = $validated['language'];
        $sourceName = trim($validated['dish_name']);
        $sourceIngredientNames = $ingredients->map(fn (Ingredient $ingredient) => trim((string) (
            $selected->get((int) $ingredient->ingredient_id)['name']
                ?? $this->canonicalIngredientName($ingredient, $language)
                ?? $ingredient->ingredient_name
        )))->values();
        $sourceIngredients = $sourceIngredientNames->implode(', ');
        $sourceInstructions = trim($validated['recipe_instructions'] ?? $validated['recipe_instructions_' . $language] ?? '');
        if ($sourceInstructions === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'recipe_instructions' => ['The recipe instructions field is required.'],
            ]);
        }
        $this->validateContentLanguage($validated['ingredients'], 'name', $language, $sourceInstructions);
        try {
            $translated = $gemini->translateDishContent(
                $sourceName,
                $sourceIngredients,
                $sourceInstructions,
                $language
            );
            $missingIngredientTranslations = $this->translateMissingIngredientNames(
                $ingredients,
                $sourceIngredientNames->all(),
                $language,
                $gemini,
                $this->splitTranslatedIngredientNames($translated['ingredients'], $ingredients->count())
            );
            $source = [
                'dish_name' => $sourceName,
                'ingredients' => $sourceIngredients,
                'recipe_instructions' => $sourceInstructions,
            ];
            $target = [
                'dish_name' => $translated['dish_name'],
                'ingredients' => $translated['ingredients'],
                'recipe_instructions' => $translated['recipe_instructions'],
            ];
            $vietnamese = $language === 'vi' ? $source : $target;
            $english = $language === 'en' ? $source : $target;
            $ingredientsVi = $vietnamese['ingredients'];
            $ingredientsEn = $english['ingredients'];
        } catch (DishNameTranslationException $exception) {
            report($exception);
            return $this->dishNameInvalidResponse();
        } catch (\Illuminate\Http\Client\ConnectionException|\Illuminate\Http\Client\RequestException|\RuntimeException $exception) {
            report($exception);
            return response()->json([
                'success' => false,
                'code' => 'translation_unavailable',
                'message' => 'Không thể tạo bản dịch song ngữ. Món ăn chưa được tạo; vui lòng thử lại.',
            ], 503);
        }

        if ($this->hasDuplicateDishName($vietnamese['dish_name'], $suggestion?->dish_id)) {
            return $this->dishNameDuplicateResponse();
        }

        $directory = public_path('dishes');
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            return response()->json([
                'code' => 'image_directory_unavailable',
                'message' => 'Không thể tạo thư mục lưu hình món ăn.',
            ], 500);
        }
        $image = $request->file('image');
        $imageName = null;
        $imageWasMoved = false;
        try {
            $dish = DB::transaction(function () use ($validated, $vietnamese, $english, $ingredients, $selected, $ingredientsVi, $ingredientsEn, $missingIngredientTranslations, $language, $image, $directory, $tieredService, $tieredConfig, $fixedPriceDish, &$imageName, &$imageWasMoved): Dish {
                DB::table('dish_types')->orderBy('type_id')->lockForUpdate()->first();
                $dish = new Dish();
                if ($this->hasDuplicateDishName($vietnamese['dish_name'])) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException($this->dishNameDuplicateResponse());
                }
                $dish->fill([
                    'dish_id' => $this->nextAvailableDishId(),
                    'dish_name' => $vietnamese['dish_name'],
                    'dish_name_en' => $english['dish_name'],
                    'type_id' => $validated['type_id'],
                    'price' => $validated['price'],
                    'image_url' => 'pending.jpg',
                    'is_bestseller' => false,
                    // New menu items require an explicit admin approval before sale.
                    'is_active' => false,
                    'ingredients' => $ingredientsVi,
                    'ingredients_en' => $ingredientsEn,
                    'recipe_instructions' => $vietnamese['recipe_instructions'],
                    'recipe_instructions_en' => $english['recipe_instructions'],
                ]);

                $imageName = $dish->dish_id . '.jpg';
                $imagePath = $directory . DIRECTORY_SEPARATOR . $imageName;
                if (is_file($imagePath)) {
                    throw new \RuntimeException('A dish image already exists for this dish ID.');
                }
                $image->move($directory, $imageName);
                $imageWasMoved = true;
                $dish->image_url = $imageName;
                $dish->save();
                $this->synchronizeDishIdSequence();

                $targetColumn = $language === 'vi' ? 'ingredient_name' : 'ingredient_name_vi';
                foreach ($missingIngredientTranslations as $ingredientId => $translatedName) {
                    $ingredient = $ingredients->firstWhere('ingredient_id', (int) $ingredientId);
                    if ($ingredient && !$ingredient->{$targetColumn}) {
                        $ingredient->update([$targetColumn => $translatedName]);
                    }
                }

                foreach ($validated['ingredients'] as $index => $item) {
                    $ingredientId = (int) $item['ingredient_id'];
                    DishIngredientRule::updateOrCreate([
                        'dish_id' => $dish->dish_id, 'ingredient_id' => $ingredientId,
                    ], [
                        'role' => $item['role'],
                        'slot_key' => 'ingredient_' . $ingredientId,
                        'sort_order' => $index,
                    ]);
                }

                if ($fixedPriceDish) {
                    $tieredService->persistFixedPriceDish($dish, $selected->keys()->map(fn ($id) => (int) $id)->all(), (int) $validated['price'], json_decode($validated['tiered_recipe'], true)['stock_quantities'] ?? [], $language);
                } else {
                    $tieredService->persist($dish, $tieredConfig['input'], $tieredConfig['ingredient_ids'], $tieredConfig['group'], $tieredConfig['prices'], $tieredConfig['normalized'], $tieredConfig['measurements'], $tieredConfig['margin'], $tieredConfig['tax'], $tieredConfig['fixed_cost']);
                }
                app(DishIngredientAvailabilityService::class)->syncForIngredientIds($selected->keys()->all());

                return $dish;
            });
            return response()->json([
                'success' => true,
                'message' => 'Thêm món ăn thành công!',
                'data' => $dish,
            ]);
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $exception) {
            return $exception->getResponse();
        } catch (UniqueConstraintViolationException $exception) {
            if ($imageWasMoved && $imageName) {
                $uploadedPath = $directory . DIRECTORY_SEPARATOR . $imageName;
                if (is_file($uploadedPath)) {
                    unlink($uploadedPath);
                }
            }
            Log::warning('Dish creation rejected due to a unique constraint.', ['exception' => $exception]);
            return $this->dishNameDuplicateResponse();
        } catch (\Throwable $exception) {
            $uploadedPath = $imageName ? $directory . DIRECTORY_SEPARATOR . $imageName : null;
            if ($imageWasMoved && $uploadedPath && is_file($uploadedPath)) {
                unlink($uploadedPath);
            }
            Log::error('Dish creation failed.', ['exception' => $exception]);
            return response()->json([
                'success' => false,
                'code' => 'dish_create_failed',
                'message' => 'Không thể tạo món ăn. Vui lòng kiểm tra tên món và thử lại.',
            ], 500);
        }
    }

    private function nextAvailableDishId(): int
    {
        $nextId = (int) DB::table('dishes')->max('dish_id') + 1;
        while (is_file(public_path('dishes/' . $nextId . '.jpg'))) $nextId++;

        return $nextId;
    }

    private function hasDuplicateDishName(string $name, ?int $exceptDishId = null): bool
    {
        $normalizedName = Str::lower(Str::squish($name));
        $query = Dish::query()->whereNotNull('dish_name');

        if ($exceptDishId !== null) {
            $query->where('dish_id', '<>', $exceptDishId);
        }

        return $query->pluck('dish_name')->contains(fn ($dishName): bool =>
            Str::lower(Str::squish((string) $dishName)) === $normalizedName
        );
    }

    private function dishNameDuplicateResponse()
    {
        return response()->json([
            'success' => false,
            'code' => 'dish_name_duplicate',
            'message' => 'Tên món tiếng Việt đã tồn tại. Vui lòng chọn tên khác.',
        ], 422);
    }

    private function synchronizeDishIdSequence(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "SELECT setval(pg_get_serial_sequence('dishes', 'dish_id'), COALESCE((SELECT MAX(dish_id) FROM dishes), 1), EXISTS(SELECT 1 FROM dishes))"
            );
        }
    }

    private function canonicalIngredientName(Ingredient $ingredient, string $language): ?string
    {
        $name = $language === 'en'
            ? $ingredient->ingredient_name
            : $ingredient->ingredient_name_vi;

        if (
            $language === 'en'
            && $ingredient->ingredient_name
            && $ingredient->ingredient_name_vi
            && $this->normalizeIngredientName($ingredient->ingredient_name)
                === $this->normalizeIngredientName($ingredient->ingredient_name_vi)
        ) {
            return null;
        }

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    private function ingredientReviewKey(string $name, string $language, ?int $ingredientId): string
    {
        return 'ingredient-review:v2:' . auth()->id() . ':' . hash('sha256', json_encode([
            $language, $ingredientId, trim($name),
        ], JSON_THROW_ON_ERROR));
    }

    public function validateRecipeInstructions(string $recipe, string $language): void
    {
        $en = $language === 'en';
        $reviewKey = 'dish-recipe-review:v1:'.auth()->id().':'.hash('sha256', $language.'\n'.$recipe);
        if (cache()->has($reviewKey)) return;
        try {
            $gemini = app(GeminiChatbotService::class);
            $validLanguage = $gemini->validateDishContentLanguage([
                'recipe_instructions' => ['kind' => 'recipe', 'text' => $recipe],
            ], $language);
            if ($validLanguage[0] !== true) {
                throw ValidationException::withMessages(['recipe_instructions' => $en
                    ? 'Write all recipe instructions in English.' : 'Hãy viết toàn bộ công thức bằng tiếng Việt.']);
            }

            $words = preg_match_all("/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*(?:[-’'][\p{L}\p{N}][\p{L}\p{M}\p{N}]*)*/u", $recipe);
            if ($words === false || $words > 1000 || strlen($recipe) > 60000) {
                throw ValidationException::withMessages(['recipe_instructions' => $en
                    ? 'Recipe instructions must be no longer than 1,000 words and fit in the recipe field.'
                    : 'Hướng dẫn nấu tối đa 1.000 từ và phải vừa trong trường công thức.']);
            }

            $quality = RestaurantContentPolicy::containsKnownAbuse($recipe)
                ? ['appropriate' => false]
                : $gemini->validateRecipeQuality($recipe);
            if (!$quality['appropriate']) {
                throw ValidationException::withMessages(['recipe_instructions' => $en
                    ? 'The recipe instructions are inappropriate or unsafe.' : 'Hướng dẫn nấu không phù hợp hoặc không an toàn.']);
            }
            if (!$quality['meaningful']) {
                throw ValidationException::withMessages(['recipe_instructions' => $en
                    ? 'Write coherent, actionable cooking instructions.' : 'Hãy viết các bước nấu có nghĩa và có thể thực hiện.']);
            }
            cache()->put($reviewKey, true, now()->addHours(24));
        } catch (\Illuminate\Http\Client\ConnectionException|\Illuminate\Http\Client\RequestException|\RuntimeException $exception) {
            report($exception);
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'message' => $en ? 'Recipe verification is unavailable. Please try again.'
                    : 'Chưa thể kiểm tra hướng dẫn nấu. Vui lòng thử lại.',
            ], 503));
        }
    }

    private function validateContentLanguage(array $ingredients, string $nameField, string $language, ?string $recipe, ?Dish $dish = null): void
    {
        $english = $language === 'en';
        $catalog = Ingredient::query()->whereIn('ingredient_id', array_filter(array_column($ingredients, 'ingredient_id')))->get()->keyBy('ingredient_id');
        $storedNames = $dish ? explode(',', (string) ($english ? $dish->ingredients_en : $dish->ingredients)) : [];
        $storedIds = $dish?->ingredientRules()->orderBy('sort_order')->pluck('ingredient_id')->all() ?? [];
        $fields = [];
        foreach ($ingredients as $index => $item) {
            $name = trim($item[$nameField]);
            if (RestaurantContentPolicy::containsKnownAbuse($name)) {
                throw ValidationException::withMessages(["ingredients.{$index}.{$nameField}" => $english
                    ? 'This ingredient name is inappropriate. Please choose another name.'
                    : 'Tên nguyên liệu không phù hợp. Vui lòng đặt lại.']);
            }
            $id = $item['ingredient_id'] ?? null;
            $ingredient = $catalog->get($id);
            $canonical = $ingredient ? $this->canonicalIngredientName($ingredient, $language) : null;
            $storedIndex = $id === null ? false : array_search($id, $storedIds);
            $storedName = $storedIndex === false ? null : trim($storedNames[$storedIndex] ?? '');
            if ($name === $canonical || $name === $storedName
                || cache()->has($this->ingredientReviewKey($name, $language, $id))) {
                continue;
            }
            $fields["ingredients.{$index}.{$nameField}"] = ['kind' => 'ingredient', 'text' => $name];
        }
        $storedRecipe = $dish ? trim((string) ($english ? $dish->recipe_instructions_en : $dish->recipe_instructions)) : null;
        if ($recipe !== null && $recipe !== $storedRecipe) {
            $this->validateRecipeInstructions($recipe, $language);
        }
        if (!$fields) {
            return;
        }

        try {
            $valid = app(GeminiChatbotService::class)->validateDishContentLanguage($fields, $language);
        } catch (\Illuminate\Http\Client\ConnectionException|\Illuminate\Http\Client\RequestException|\RuntimeException $exception) {
            report($exception);
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'message' => $english ? 'Language verification is temporarily unavailable. Please try again.'
                    : 'Tạm thời chưa thể kiểm tra ngôn ngữ. Vui lòng thử lại.',
            ], 503));
        }

        $errors = [];
        foreach (array_keys($fields) as $index => $field) {
            if ($valid[$index] !== true) {
                $errors[$field] = $english
                    ? 'Enter an appropriate, meaningful ingredient name in English.'
                    : 'Hãy nhập tên nguyên liệu tiếng Việt phù hợp và có nghĩa.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        foreach ($ingredients as $item) {
            cache()->put($this->ingredientReviewKey(trim($item[$nameField]), $language, $item['ingredient_id'] ?? null), true, now()->addHours(24));
        }
    }

    private function translateMissingIngredientNames(
        \Illuminate\Database\Eloquent\Collection $ingredients,
        array $sourceNames,
        string $sourceLanguage,
        GeminiChatbotService $gemini,
        ?array $translatedNames = null
    ): array {
        $targetColumn = $sourceLanguage === 'vi' ? 'ingredient_name' : 'ingredient_name_vi';
        $missing = [];

        foreach ($ingredients->values() as $index => $ingredient) {
            if (!trim((string) $ingredient->{$targetColumn})) {
                $missing[] = [
                    'ingredient_id' => (int) $ingredient->ingredient_id,
                    'source_name' => $sourceNames[$index],
                    'index' => $index,
                ];
            }
        }

        if ($missing === []) {
            return [];
        }

        if ($translatedNames !== null && count($translatedNames) === $ingredients->count()) {
            $result = [];
            foreach ($missing as $item) {
                $translatedName = trim((string) ($translatedNames[$item['index']] ?? ''));
                if ($translatedName !== '') {
                    $result[$item['ingredient_id']] = $translatedName;
                }
            }

            if (count($result) === count($missing)) {
                return $result;
            }
        }

        $translated = $gemini->translateIngredientNames(
            array_column($missing, 'source_name'),
            $sourceLanguage
        );

        $result = [];
        foreach ($missing as $index => $ingredient) {
            $result[$ingredient['ingredient_id']] = $translated[$index];
        }

        return $result;
    }

    private function splitTranslatedIngredientNames(string $translatedIngredients, int $expectedCount): ?array
    {
        $names = array_values(array_filter(
            array_map('trim', explode(',', $translatedIngredients)),
            static fn (string $name): bool => $name !== ''
        ));

        return count($names) === $expectedCount ? $names : null;
    }

    private function normalizeIngredientName(string $name): string
    {
        $name = Str::ascii(\App\Support\IngredientIdentity::key($name));
        $name = preg_replace('/\\b(?:chopped|diced|shredded|sliced|finely|roughly|fresh|kernels|meat)\\b/u', ' ', $name);
        $name = preg_replace('/\\b(?:thai hat luu|thai soi|thai lat|bam nho|cat nho|xe soi|bao soi|tuoi)\\b/u', ' ', $name);
        $name = preg_replace('/^(?:thit )(?=(?:ga|heo|bo|vit)\\b)/u', '', $name);
        $name = preg_replace('/^hat (?=(?:bap|ngo)\\b)/u', '', $name);
        $name = preg_replace('/\\bngo\\b/u', 'bap', $name);
        return trim((string) preg_replace('/\\s+/u', ' ', $name));
    }

    private function recipeInstructionStepCount(string $instructions): int
    {
        $steps = preg_split('/\r\n|\r|\n/', trim($instructions)) ?: [];
        return count(array_filter(array_map(
            static fn (string $step): string => trim((string) preg_replace('/^\s*(?:\d+[.)]\s*|[-*]\s*)/', '', $step)),
            $steps
        ), static fn (string $step): bool => $step !== ''));
    }

    private function rolePriority(string $role): int
    {
        return match ($role) {
            'required_fixed' => 3,
            'required_replaceable' => 2,
            default => 1,
        };
    }

    public function updateDish(Request $request, $id, GeminiChatbotService $gemini, \App\Services\TieredRecipeService $tieredService)
    {
        $dish = Dish::findOrFail($id);
        if ($dish->is_active) {
            return $this->activeDishEditBlockedResponse($request);
        }
        $this->assertWinningDishCompleted($dish->dish_id);

        if (is_array($request->input('ingredients'))) {
            return $this->updateDishWithConfirmedIngredients($request, $dish, $gemini, $tieredService);
        }

        $validated = $request->validate([
            'dish_name' => 'required|string|max:255',
            'type_id' => 'required|exists:dish_types,type_id',
            'price' => 'required|numeric|min:0',
            'language' => 'required|in:vi,en',
            'image' => 'nullable|image|mimes:jpeg,jpg|max:5120',
            'ingredients' => 'required|string',
            'recipe_instructions' => 'required|string',
        ]);

        if (!$this->dishTypeSupportsTieredPortions($validated['type_id'])
            || (int) $validated['type_id'] !== (int) $dish->type_id
            || (float) $validated['price'] !== (float) $dish->price) {
            return response()->json([
                'code' => 'pricing_requires_confirmed_ingredients',
                'message' => $validated['language'] === 'en'
                    ? 'Confirm the ingredients and recipe before saving this dish type or price.'
                    : 'Hãy xác nhận lại nguyên liệu và công thức trước khi lưu loại món hoặc mức giá này.',
            ], 422);
        }

        $language = $validated['language'];
        $name = trim($validated['dish_name']);
        $storedName = trim((string) $dish->getRawOriginal($language === 'en' ? 'dish_name_en' : 'dish_name'));
        if ($storedName === '' || $name !== $storedName) {
            return $this->dishNameInvalidResponse();
        }

        $ingredients = trim($validated['ingredients']);
        $instructions = trim($validated['recipe_instructions']);
        $storedIngredients = trim((string) ($language === 'en' ? $dish->ingredients_en : $dish->ingredients));
        $this->validateContentLanguage($ingredients === $storedIngredients ? [] : array_map(
            fn (string $name) => ['name' => trim($name)], explode(',', $ingredients)
        ), 'name', $language, $instructions, $dish);
        $sourceFields = $language === 'vi'
            ? ['dish_name', 'ingredients', 'recipe_instructions']
            : ['dish_name_en', 'ingredients_en', 'recipe_instructions_en'];
        $currentSource = [
            $dish->getRawOriginal($sourceFields[0]),
            $dish->getRawOriginal($sourceFields[1]),
            $dish->getRawOriginal($sourceFields[2]),
        ];
        $translated = null;
        $targetFields = $language === 'vi'
            ? ['dish_name_en', 'ingredients_en', 'recipe_instructions_en']
            : ['dish_name', 'ingredients', 'recipe_instructions'];
        $translationIsIncomplete = collect($targetFields)
            ->contains(fn (string $field): bool => !trim((string) $dish->getRawOriginal($field)));
        if (
            [$name, $ingredients, $instructions] !== $currentSource
            || $translationIsIncomplete
        ) {
            try {
                $translated = $gemini->translateDishContent($name, $ingredients, $instructions, $language);
            } catch (DishNameTranslationException $exception) {
                report($exception);
                return $this->dishNameInvalidResponse();
            } catch (\Illuminate\Http\Client\ConnectionException|\Illuminate\Http\Client\RequestException|\RuntimeException $exception) {
                report($exception);
                return response()->json([
                    'code' => 'translation_unavailable',
                    'message' => 'Không thể đồng bộ bản dịch song ngữ. Món ăn chưa được cập nhật; vui lòng thử lại.',
                ], 503);
            }
        }

        try {
            $data = [
                'dish_name' => $language === 'vi' ? $name : ($dish->dish_name ?: $translated['dish_name']),
                'dish_name_en' => $language === 'en' ? $name : ($dish->dish_name_en ?: $translated['dish_name']),
                'type_id' => $request->type_id,
                'price' => $request->price,
                'ingredients' => $language === 'vi' ? $ingredients : ($translated['ingredients'] ?? $dish->ingredients),
                'ingredients_en' => $language === 'en' ? $ingredients : ($translated['ingredients'] ?? $dish->ingredients_en),
                'recipe_instructions' => $language === 'vi' ? $instructions : ($translated['recipe_instructions'] ?? $dish->recipe_instructions),
                'recipe_instructions_en' => $language === 'en' ? $instructions : ($translated['recipe_instructions'] ?? $dish->recipe_instructions_en),
            ];
            if ($this->hasDuplicateDishName((string) $data['dish_name'], (int) $dish->dish_id)) {
                return $this->dishNameDuplicateResponse();
            }

            $stagedImage = $this->stageDishImage($request, (int) $dish->dish_id);
            $oldImageName = basename((string) $dish->getRawOriginal('image_url'));
            $imageBackup = null;
            $imagePath = public_path('dishes/' . $dish->dish_id . '.jpg');
            $imageWasReplaced = false;
            if ($stagedImage) {
                $imageBackup = $imagePath . '.' . bin2hex(random_bytes(4)) . '.bak';
                if (is_file($imagePath) && !rename($imagePath, $imageBackup)) {
                    throw new \RuntimeException('Unable to back up the existing dish image.');
                }
                if (!rename($stagedImage, $imagePath)) {
                    if ($imageBackup && is_file($imageBackup)) {
                        rename($imageBackup, $imagePath);
                    }
                    throw new \RuntimeException('Unable to replace the dish image.');
                }
                $stagedImage = null;
                $imageWasReplaced = true;
                $data['image_url'] = $dish->dish_id . '.jpg';
            }
            DB::transaction(function () use ($dish, $data, $request): void {
                $lockedDish = Dish::query()->lockForUpdate()->findOrFail($dish->dish_id);
                $this->assertDishHiddenForEdit($lockedDish, $request);
                $lockedDish->update($data);
            });
            if ($imageWasReplaced) {
                if ($imageBackup && is_file($imageBackup)) {
                    unlink($imageBackup);
                }
                if ($oldImageName !== '' && $oldImageName !== $dish->dish_id . '.jpg') {
                    $oldImagePath = public_path('dishes/' . $oldImageName);
                    if (is_file($oldImagePath)) {
                        unlink($oldImagePath);
                    }
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Cập nhật món ăn thành công!'
            ]);
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $exception) {
            if (isset($stagedImage) && $stagedImage && is_file($stagedImage)) {
                unlink($stagedImage);
            }
            if (!empty($imageWasReplaced) && is_file($imagePath)) {
                unlink($imagePath);
                if ($imageBackup && is_file($imageBackup)) rename($imageBackup, $imagePath);
            }
            return $exception->getResponse();
        } catch (UniqueConstraintViolationException $exception) {
            if (isset($stagedImage) && $stagedImage && is_file($stagedImage)) {
                unlink($stagedImage);
            }
            if (!empty($imageWasReplaced) && is_file($imagePath)) {
                unlink($imagePath);
                if ($imageBackup && is_file($imageBackup)) {
                    rename($imageBackup, $imagePath);
                }
            }
            Log::warning('Dish update rejected due to a unique constraint.', ['exception' => $exception]);
            return $this->dishNameDuplicateResponse();
        } catch (\Exception $e) {
            if (isset($stagedImage) && $stagedImage && is_file($stagedImage)) {
                unlink($stagedImage);
            }
            if (!empty($imageWasReplaced) && is_file($imagePath)) {
                unlink($imagePath);
                if ($imageBackup && is_file($imageBackup)) {
                    rename($imageBackup, $imagePath);
                }
            }
            report($e);
            return response()->json([
                'success' => false,
                'code' => 'dish_update_failed',
                'message' => 'Không thể cập nhật món ăn. Vui lòng thử lại.',
            ], 500);
        }
    }

    private function updateDishWithConfirmedIngredients(
        Request $request,
        Dish $dish,
        GeminiChatbotService $gemini,
        \App\Services\TieredRecipeService $tieredService
    ) {
        $validated = $request->validate([
            'dish_name' => 'required|string|max:255',
            'type_id' => 'required|exists:dish_types,type_id',
            'price' => 'required|numeric|min:0',
            'language' => 'required|in:vi,en',
            'image' => 'nullable|image|mimes:jpeg,jpg|max:5120',
            'ingredients' => 'required|array|min:1|max:40',
            'ingredients.*.ingredient_id' => 'required|integer|distinct',
            'ingredients.*.name' => 'required|string|max:255',
            'ingredients.*.role' => 'required|in:required_replaceable,required_fixed,optional',
            'recipe_instructions' => 'nullable|string',
            'recipe_instructions_vi' => 'nullable|string',
            'recipe_instructions_en' => 'nullable|string',
            'tiered_recipe' => 'required|string',
        ]);

        $language = $validated['language'];
        $dishName = trim($validated['dish_name']);
        $storedName = trim((string) $dish->getRawOriginal($language === 'en' ? 'dish_name_en' : 'dish_name'));
        if ($storedName === '' || $dishName !== $storedName) {
            return $this->dishNameInvalidResponse();
        }

        $selected = collect($validated['ingredients'])
            ->keyBy(fn (array $item) => (int) $item['ingredient_id']);
        $ingredients = Ingredient::query()
            ->whereIn('ingredient_id', $selected->keys())
            ->get()->sortBy(fn ($ingredient) => $selected->keys()->search((int) $ingredient->ingredient_id))->values();
        if ($ingredients->count() !== $selected->count()) {
            return response()->json([
                'code' => 'ingredient_list_invalid',
                'message' => 'Danh sách nguyên liệu chưa được xác nhận.',
            ], 422);
        }
        $this->assertIngredientsApprovedForRecipe($ingredients, $language);
        $fixedPriceDish = !$this->dishTypeSupportsTieredPortions($validated['type_id']);
        if ($fixedPriceDish) {
            $this->validateFixedPricePayload($validated['tiered_recipe'], $validated['price'], $validated['language'], $selected->keys()->map(fn ($id) => (int) $id)->all());
            $tieredConfig = null;
        } else {
            $tieredConfig = $this->validateTieredRecipePayload($validated['tiered_recipe'], $selected->keys()->map(fn ($id) => (int) $id)->all(), $tieredService, $language, editing: true);
            if ((float) $validated['price'] !== (float) $tieredConfig['prices']['standard']) {
                throw ValidationException::withMessages(['price' => $language === 'en'
                    ? 'The dish price must match the standard portion price.'
                    : 'Giá món phải khớp với giá khẩu phần vừa.']);
            }
        }

        $sourceIngredientNames = $ingredients->map(fn (Ingredient $ingredient) => trim((string) (
            $selected->get((int) $ingredient->ingredient_id)['name']
                ?? $this->canonicalIngredientName($ingredient, $language)
                ?? $ingredient->ingredient_name
        )))->values();
        $sourceIngredients = $sourceIngredientNames->implode(', ');
        $sourceRecipe = trim($validated['recipe_instructions'] ?? $validated['recipe_instructions_' . $language] ?? '');
        if ($sourceRecipe === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'recipe_instructions' => ['The recipe instructions field is required.'],
            ]);
        }
        $this->validateContentLanguage($validated['ingredients'], 'name', $language, $sourceRecipe, $dish);

        try {
            $sourceColumn = $language === 'en' ? 'ingredients_en' : 'ingredients';
            $recipeColumn = $language === 'en' ? 'recipe_instructions_en' : 'recipe_instructions';
            $targetColumn = $language === 'en' ? 'ingredients' : 'ingredients_en';
            $targetRecipeColumn = $language === 'en' ? 'recipe_instructions' : 'recipe_instructions_en';
            $translationStepsMatch = $this->recipeInstructionStepCount($sourceRecipe)
                === $this->recipeInstructionStepCount((string) $dish->{$targetRecipeColumn});
            $unchanged = $sourceIngredients === $dish->{$sourceColumn} && $sourceRecipe === $dish->{$recipeColumn}
                && trim((string) $dish->{$targetColumn}) !== '' && trim((string) $dish->{$targetRecipeColumn}) !== ''
                && $translationStepsMatch;
            $translated = $unchanged
                ? ['dish_name' => $language === 'en' ? $dish->dish_name : $dish->dish_name_en, 'ingredients' => $dish->{$targetColumn}, 'recipe_instructions' => $dish->{$targetRecipeColumn}]
                : $gemini->translateDishContent($dishName, $sourceIngredients, $sourceRecipe, $language);
            $missingIngredientTranslations = $this->translateMissingIngredientNames(
                $ingredients,
                $sourceIngredientNames->all(),
                $language,
                $gemini,
                $this->splitTranslatedIngredientNames($translated['ingredients'], $ingredients->count())
            );
            $source = [
                'dish_name' => $dishName,
                'ingredients' => $sourceIngredients,
                'recipe_instructions' => $sourceRecipe,
            ];
            $target = [
                'dish_name' => $translated['dish_name'],
                'ingredients' => $translated['ingredients'],
                'recipe_instructions' => $translated['recipe_instructions'],
            ];
            $vietnamese = $language === 'vi' ? $source : $target;
            $english = $language === 'en' ? $source : $target;
            $dishNameVi = $language === 'vi' ? $dishName : ($dish->dish_name ?: $translated['dish_name']);
            $dishNameEn = $language === 'en' ? $dishName : ($dish->dish_name_en ?: $translated['dish_name']);
            $ingredientsVi = $vietnamese['ingredients'];
            $ingredientsEn = $english['ingredients'];
            $recipeVi = $vietnamese['recipe_instructions'];
            $recipeEn = $english['recipe_instructions'];
        } catch (DishNameTranslationException $exception) {
            report($exception);
            return $this->dishNameInvalidResponse();
        } catch (\Illuminate\Http\Client\ConnectionException|\Illuminate\Http\Client\RequestException|\RuntimeException $exception) {
            report($exception);
            return response()->json([
                'code' => 'translation_unavailable',
                'message' => 'Không thể tạo bản tiếng Anh mới. Món ăn chưa được cập nhật; vui lòng thử lại.',
            ], 503);
        }

        if ($this->hasDuplicateDishName($dishNameVi, (int) $dish->dish_id)) {
            return $this->dishNameDuplicateResponse();
        }

        $stagedImage = null;
        $imageBackup = null;
        $imageWasReplaced = false;
        $imagePath = public_path('dishes/' . $dish->dish_id . '.jpg');
        $oldImageName = basename((string) $dish->getRawOriginal('image_url'));
        try {
            if ($request->hasFile('image')) {
                $stagedImage = $this->stageDishImage($request, (int) $dish->dish_id);
                if (is_file($imagePath)) {
                    $imageBackup = $imagePath . '.' . bin2hex(random_bytes(4)) . '.bak';
                    if (!rename($imagePath, $imageBackup)) {
                        throw new \RuntimeException('Unable to back up the existing dish image.');
                    }
                }
                if (!rename($stagedImage, $imagePath)) {
                    if ($imageBackup && is_file($imageBackup)) {
                        rename($imageBackup, $imagePath);
                        $imageBackup = null;
                    }
                    throw new \RuntimeException('Unable to replace the dish image.');
                }
                $stagedImage = null;
                $imageWasReplaced = true;
            }

            DB::transaction(function () use (
                $dish,
                $validated,
                $dishNameVi,
                $dishNameEn,
                $ingredients,
                $ingredientsVi,
                $ingredientsEn,
                $recipeVi,
                $recipeEn,
                $missingIngredientTranslations,
                $language,
                $request,
                $tieredService,
                $tieredConfig,
                $fixedPriceDish
            ): void {
                $lockedDish = Dish::query()->lockForUpdate()->findOrFail($dish->dish_id);
                $this->assertDishHiddenForEdit($lockedDish, $request);
                $oldIngredientIds = $lockedDish->ingredientRules()
                    ->pluck('ingredient_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $newIngredientIds = array_map(
                    fn (array $item): int => (int) $item['ingredient_id'],
                    $validated['ingredients']
                );
                $removedIngredientIds = array_values(array_diff($oldIngredientIds, $newIngredientIds));

                $targetColumn = $language === 'vi' ? 'ingredient_name' : 'ingredient_name_vi';
                foreach ($missingIngredientTranslations as $ingredientId => $translatedName) {
                    $ingredient = $ingredients->firstWhere('ingredient_id', (int) $ingredientId);
                    if ($ingredient && !$ingredient->{$targetColumn}) {
                        $ingredient->update([$targetColumn => $translatedName]);
                    }
                }

                foreach ($validated['ingredients'] as $index => $item) {
                    DishIngredientRule::updateOrCreate(
                        [
                            'dish_id' => $lockedDish->dish_id,
                            'ingredient_id' => (int) $item['ingredient_id'],
                        ],
                        [
                            'role' => $item['role'],
                            'slot_key' => 'ingredient_' . (int) $item['ingredient_id'],
                            'sort_order' => $index,
                        ]
                    );
                }

                if ($removedIngredientIds !== []) {
                    DishIngredientRule::query()
                        ->where('dish_id', $lockedDish->dish_id)
                        ->whereIn('ingredient_id', $removedIngredientIds)
                        ->delete();

                }

                $lockedDish->update([
                    'dish_name' => $dishNameVi,
                    'dish_name_en' => $dishNameEn,
                    'type_id' => $validated['type_id'],
                    'price' => $validated['price'],
                    'ingredients' => $ingredientsVi,
                    'ingredients_en' => $ingredientsEn,
                    'recipe_instructions' => $recipeVi,
                    'recipe_instructions_en' => $recipeEn,
                    ...($request->hasFile('image') ? ['image_url' => $dish->dish_id . '.jpg'] : []),
                ]);

                if ($fixedPriceDish) {
                    $tieredService->persistFixedPriceDish($lockedDish, $newIngredientIds, (int) $validated['price'], json_decode($validated['tiered_recipe'], true)['stock_quantities'] ?? [], $language);
                } else {
                    $tieredService->persist($lockedDish, $tieredConfig['input'], $tieredConfig['ingredient_ids'], $tieredConfig['group'], $tieredConfig['prices'], $tieredConfig['normalized'], $tieredConfig['measurements'], $tieredConfig['margin'], $tieredConfig['tax'], $tieredConfig['fixed_cost']);
                }

                $this->recordEditedRecipeRevision($lockedDish, $fixedPriceDish ? [] : $tieredConfig['normalized']);

                app(DishIngredientAvailabilityService::class)->syncForIngredientIds([
                    ...$oldIngredientIds,
                    ...$newIngredientIds,
                ]);
            });

            if ($imageBackup && is_file($imageBackup)) {
                unlink($imageBackup);
            }
            if ($request->hasFile('image') && $oldImageName !== '' && $oldImageName !== $dish->dish_id . '.jpg') {
                $oldImagePath = public_path('dishes/' . $oldImageName);
                if (is_file($oldImagePath)) {
                    unlink($oldImagePath);
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Cập nhật món ăn thành công!',
                'data' => $dish->fresh(),
            ]);
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $exception) {
            if ($stagedImage && is_file($stagedImage)) unlink($stagedImage);
            if ($imageWasReplaced && is_file($imagePath)) unlink($imagePath);
            if ($imageBackup && is_file($imageBackup)) rename($imageBackup, $imagePath);
            return $exception->getResponse();
        } catch (UniqueConstraintViolationException $exception) {
            if ($stagedImage && is_file($stagedImage)) {
                unlink($stagedImage);
            }
            if ($imageWasReplaced && is_file($imagePath)) {
                unlink($imagePath);
            }
            if ($imageBackup && is_file($imageBackup)) {
                rename($imageBackup, $imagePath);
            }
            Log::warning('Dish update rejected due to a unique constraint.', ['exception' => $exception]);
            return $this->dishNameDuplicateResponse();
        } catch (\Throwable $exception) {
            if ($stagedImage && is_file($stagedImage)) {
                unlink($stagedImage);
            }
            if ($imageWasReplaced && is_file($imagePath)) {
                unlink($imagePath);
            }
            if ($imageBackup && is_file($imageBackup)) {
                rename($imageBackup, $imagePath);
            }
            if ($exception instanceof ValidationException) {
                throw $exception;
            }
            report($exception);
            return response()->json([
                'success' => false,
                'code' => 'dish_update_failed',
                'message' => 'Không thể cập nhật món ăn. Vui lòng thử lại.',
            ], 500);
        }
    }

    private function stageDishImage(Request $request, int $dishId): ?string
    {
        if (!$request->hasFile('image')) {
            return null;
        }

        $directory = public_path('dishes');
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create the dishes image directory.');
        }
        $filename = '.dish-' . $dishId . '-' . bin2hex(random_bytes(8)) . '.tmp';
        $file = $request->file('image')->move($directory, $filename);

        return $file->getPathname();
    }

    private function dishNameInvalidResponse()
    {
        return response()->json([
            'success' => false,
            'code' => 'dish_name_invalid',
            'message' => 'Tên món không đúng chính tả, không hợp lệ hoặc không đúng ngôn ngữ đang chọn. Vui lòng kiểm tra lại tên món.',
        ], 422);
    }

    private function activeDishEditBlockedResponse(Request $request)
    {
        $english = \App\Support\PreferredLanguage::fromRequest($request) === 'en';
        return response()->json([
            'success' => false,
            'code' => 'active_dish_must_be_hidden',
            'message' => $english
                ? 'Hide this dish before editing. Saved changes stay hidden; use Show or Approve and publish separately to sell it again.'
                : 'Hãy ẩn món trước khi chỉnh sửa. Lưu xong món vẫn ở trạng thái ẩn; dùng thao tác Hiện hoặc Duyệt và bật bán riêng để bán lại.',
        ], 409);
    }

    private function assertDishHiddenForEdit(Dish $dish, Request $request): void
    {
        if ($dish->is_active) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException($this->activeDishEditBlockedResponse($request));
        }
    }

    /**
     * Ẩn / hiện món ăn khỏi danh sách bán (không xóa dữ liệu, chỉ đổi cờ is_active)
     */
    public function toggleStatus($id)
    {
        $dish = DB::transaction(function () use ($id): ?Dish {
            $dish = Dish::query()->lockForUpdate()->find($id);
            if (!$dish) {
                return null;
            }

            $this->assertDishFormallyCreated($dish);

            if (!$dish->is_active) {
                $this->assertWinningDishCompleted($dish->dish_id);
                if (!\App\Models\DishRecipeVersion::where('dish_id', $dish->dish_id)->where('status', 'published')->exists()) {
                    throw ValidationException::withMessages(['recipe' => 'Publish a complete recipe version before enabling this dish.']);
                }
                $this->assertDishReadyToSell($dish);
            }
            $dish->is_active = !$dish->is_active;
            $dish->save();

            app(DishIngredientAvailabilityService::class)->syncForIngredientIds(
                $dish->ingredientRules()->pluck('ingredient_id')->all()
            );

            return $dish;
        });

        if (!$dish) {
            return response()->json([
                'success' => false,
                'code' => 'dish_not_found',
                'message' => 'Không tìm thấy món ăn này.'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => $dish->is_active
                ? 'Đã đưa món ăn trở lại danh sách bán!'
                : 'Đã ẩn món ăn khỏi danh sách bán!',
            'is_active' => $dish->is_active,
        ]);
    }

    /** Save an immutable recipe draft snapshot without touching the published recipe. */
    public function saveRecipeDraft(Request $request)
    {
        if (!$request->boolean('create_now')) return $this->persistRecipeDraft($request);
        $createdImage = null;
        try {
            return DB::transaction(function () use ($request, &$createdImage) {
                $saved = $this->persistRecipeDraft($request)->getData(true);
                $version = \App\Models\DishRecipeVersion::where('dish_id',$saved['dish_id'])->where('version',$saved['version'])->firstOrFail();
                if ($request->hasFile('image')) $createdImage = public_path('dishes/'.basename($version->snapshot['image_url']));
                $published = $this->publishRecipeDraft($request,$saved['dish_id'],$saved['version']);
                if ($published->getStatusCode() >= 400) throw new \Illuminate\Http\Exceptions\HttpResponseException($published);
                return response()->json([...$saved,'status'=>'published'],201);
            });
        } catch (\Throwable $exception) {
            if ($createdImage && is_file($createdImage)) @unlink($createdImage);
            throw $exception;
        }
    }

    private function persistRecipeDraft(Request $request)
    {
        if (is_string($request->input('snapshot'))) {
            $decoded = json_decode($request->input('snapshot'), true);
            if (!is_array($decoded)) throw ValidationException::withMessages(['snapshot' => 'Draft snapshot is invalid.']);
            $request->merge($decoded);
        }
        $data = $request->validate([
            'dish_id' => 'nullable|integer|exists:dishes,dish_id',
            'suggestion_id' => 'nullable|integer|min:1',
            'dish_name' => 'required|string|max:255', 'dish_name_vi' => 'nullable|string|max:255', 'dish_name_en' => 'nullable|string|max:255',
            'language' => 'nullable|in:vi,en',
            'type_id' => 'required|integer|exists:dish_types,type_id', 'price' => 'nullable|numeric|min:0',
            'image_url' => 'nullable|string|max:255', 'ingredients_text' => 'nullable|string',
            'ingredients_text_en' => 'nullable|string', 'instructions' => 'nullable|string', 'instructions_en' => 'nullable|string',
            'ingredients' => 'present|array|max:40', 'ingredients.*.ingredient_id' => 'nullable|integer',
            'ingredients.*.role' => 'required|in:required_replaceable,required_fixed,optional',
            'ingredients.*.name_vi' => 'nullable|string|max:255', 'ingredients.*.name_en' => 'nullable|string|max:255',
            'ingredients.*.approval_status' => 'nullable|in:pending,approved,rejected',
            'ingredients.*.quantity_category' => 'nullable|in:fixed,starch,protein,mushroom,other',
            'ingredients.*.quantities.is_variable' => 'nullable|boolean',
            'ingredients.*.quantities' => 'nullable|array', 'ingredients.*.quantities.unit' => 'nullable|string',
            'ingredients.*.quantities.low' => 'nullable|numeric|min:0.01', 'ingredients.*.quantities.standard' => 'nullable|numeric|min:0.01',
            'ingredients.*.quantities.high' => 'nullable|numeric|min:0.01', 'price_profile' => 'nullable|array',
        ]);
        $request->validate(['image' => 'nullable|image|mimes:jpeg,jpg|max:5120']);
        foreach ($data['ingredients'] as $row) {
            if (empty($row['ingredient_id']) && !trim((string) ($row['name_vi'] ?? '')) && !trim((string) ($row['name_en'] ?? ''))) {
                throw ValidationException::withMessages(['ingredients' => \App\Support\PreferredLanguage::fromRequest($request) === 'en' ? 'Each draft ingredient needs a name.' : 'Hãy điền tên cho mọi nguyên liệu trong bản nháp.']);
            }
        }

        // Create must fail before saving a draft, staging an image or consuming a proposal.
        if ($request->boolean('create_now')) {
            $budget = app(\App\Services\DishRecipeBudget::class);
            $budget->assertAffordable($budget->evaluate($data['ingredients'],$data['price_profile'] ?? []), \App\Support\PreferredLanguage::fromRequest($request));
        }
        $data['price'] = $data['price'] ?? 0;
        $language = $data['language'] ?? 'vi';
        $sourceName = trim($data['dish_name']);
        $sourceIngredients = trim((string) ($language === 'en' ? ($data['ingredients_text_en'] ?? $data['ingredients_text'] ?? '') : ($data['ingredients_text'] ?? '')));
        $sourceInstructions = trim((string) ($language === 'en' ? ($data['instructions_en'] ?? $data['instructions'] ?? '') : ($data['instructions'] ?? '')));
        if ($language === 'vi') {
            $data['dish_name'] = $sourceName;
            $data['ingredients_text'] = $sourceIngredients;
            $data['instructions'] = $sourceInstructions;
        } else {
            $data['dish_name_en'] = $sourceName;
            $data['ingredients_text_en'] = $sourceIngredients;
            $data['instructions_en'] = $sourceInstructions;
            $data['dish_name'] = trim((string) ($data['dish_name_vi'] ?? ''));
        }
        $dish = isset($data['dish_id']) ? Dish::findOrFail($data['dish_id']) : null;
        $suggestionId = $data['suggestion_id'] ?? null;
        if ($suggestionId && $dish) {
            throw ValidationException::withMessages(['suggestion_id' => 'A winning proposal must start as a new dish draft.']);
        }
        $draftImagePath = null;
        try {
        $version = DB::transaction(function () use ($data, $dish, $request, $suggestionId, $language, &$draftImagePath) {
            $suggestion = $suggestionId
                ? DB::table('admin_dish_suggestions')->where('id', $suggestionId)->where('status', 'pending')
                    ->whereNull('dish_id')->lockForUpdate()->first()
                : null;
            if ($suggestionId && !$suggestion) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'code' => 'suggestion_not_pending',
                    'message' => $language === 'en'
                        ? 'This winning proposal is no longer awaiting completion.'
                        : 'Đề xuất trúng giải này không còn chờ hoàn thiện.',
                ], 409));
            }
            $target = $dish ? Dish::query()->lockForUpdate()->findOrFail($dish->dish_id) : null;
            if ($target) {
                $this->assertDishHiddenForEdit($target, $request);
            }
            if (!$target) {
                $target = Dish::create([
                    'dish_name' => $data['dish_name'], 'dish_name_en' => $data['dish_name_en'] ?? '',
                    'type_id' => $data['type_id'], 'price' => $data['price'],
                    'image_url' => $data['image_url'] ?? '', 'is_active' => false,
                    'ingredients' => $data['ingredients_text'] ?? '', 'ingredients_en' => $data['ingredients_text_en'] ?? '',
                    'recipe_instructions' => $data['instructions'] ?? '', 'recipe_instructions_en' => $data['instructions_en'] ?? '',
                ]);
            }
            $number = (int) \App\Models\DishRecipeVersion::where('dish_id', $target->dish_id)->max('version') + 1;
            $snapshot = $data;
            if (empty($snapshot['image_url'])) {
                $previous = \App\Models\DishRecipeVersion::where('dish_id', $target->dish_id)->latest('version')->first();
                $snapshot['image_url'] = $previous?->snapshot['image_url'] ?? $target->image_url;
            }
            if ($request->hasFile('image')) {
                $directory = public_path('dishes');
                if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) throw new \RuntimeException('Unable to create the dishes image directory.');
                $filename = 'draft-' . $target->dish_id . '-' . $number . '-' . bin2hex(random_bytes(6)) . '.jpg';
                $draftImagePath = $directory . DIRECTORY_SEPARATOR . $filename;
                $request->file('image')->move($directory, $filename);
                $snapshot['image_url'] = $filename;
            }
            $draft = \App\Models\DishRecipeVersion::create([
                'dish_id' => $target->dish_id, 'version' => $number, 'status' => 'draft',
                'snapshot' => $snapshot, 'created_by' => $request->user()?->getAuthIdentifier(),
            ]);
            if ($suggestion) {
                DB::table('admin_dish_suggestions')->where('id', $suggestionId)->update([
                    'dish_id' => $target->dish_id, 'status' => 'approved', 'reviewed_at' => now(),
                ]);
            }
            return $draft;
        });
        } catch (\Throwable $exception) {
            if ($draftImagePath && is_file($draftImagePath)) @unlink($draftImagePath);
            throw $exception;
        }
        return response()->json(['success' => true, 'dish_id' => $version->dish_id, 'version' => $version->version, 'status' => $version->status], 201);
    }

    public function latestRecipeDraft($id)
    {
        $publishedVersion = (int) \App\Models\DishRecipeVersion::where('dish_id', $id)->where('status', 'published')->max('version');
        $draft = \App\Models\DishRecipeVersion::where('dish_id', $id)->where('status', 'draft')
            ->where('version', '>', $publishedVersion)->latest('version')->first();
        if ($draft) {
            $snapshot = $draft->snapshot;
            $snapshot['ingredients'] = app(\App\Services\DraftIngredientResolver::class)->resolve($snapshot['ingredients'] ?? []);
            $draft->setAttribute('snapshot', $snapshot);
        }
        return response()->json(['data' => $draft]);
    }

    /** Publish only after validating the full ingredient catalog, quantities and stock. */
    public function publishRecipeDraft(Request $request, $id, $version)
    {
        if (Dish::query()->findOrFail($id)->is_active) {
            return $this->activeDishEditBlockedResponse($request);
        }
        $draft = \App\Models\DishRecipeVersion::where('dish_id', $id)->where('version', $version)->where('status', 'draft')->firstOrFail();
        $snapshot = $draft->snapshot;
        $snapshot['ingredients'] = app(\App\Services\DraftIngredientResolver::class)->resolve($snapshot['ingredients'] ?? []);
        $english = \App\Support\PreferredLanguage::fromRequest($request) === 'en';
        $sourceLanguage = $snapshot['language'] ?? ($english ? 'en' : 'vi');
        $sourceKeys = $sourceLanguage === 'en' ? ['dish_name_en', 'ingredients_text_en', 'instructions_en'] : ['dish_name', 'ingredients_text', 'instructions'];
        foreach ($sourceKeys as $key) {
            if (!trim((string) ($snapshot[$key] ?? ''))) {
                throw ValidationException::withMessages(['recipe' => $english ? 'Complete the dish name, ingredients and recipe instructions before creating the dish.' : 'Hoàn thiện tên món, nguyên liệu và công thức trước khi tạo món.']);
            }
        }
        $fixedMismatch = app(\App\Services\DishRecipeDraftCompleteness::class)->fixedQuantityMismatches($snapshot,$english ? 'en' : 'vi');
        if ($fixedMismatch) throw ValidationException::withMessages(['recipe'=>($english
            ? 'Fixed ingredients must use the same quantity at all three portion sizes: '
            : 'Nguyên liệu cố định phải có cùng định lượng ở cả ba khẩu phần: ').implode(', ',$fixedMismatch).'.']);
        if (!app(\App\Services\DishRecipeDraftCompleteness::class)->isComplete($snapshot)) {
            throw ValidationException::withMessages(['recipe' => $english
                ? 'Complete the ingredient list, recipe instructions and quantities before creating the dish.'
                : 'Hoàn thiện nguyên liệu, công thức và định lượng trước khi tạo món.']);
        }
        $translationAdded = false;
        $rows = collect($snapshot['ingredients'] ?? []);
        $ids = $rows->pluck('ingredient_id')->map(fn ($v) => (int) $v)->all();
        $catalog = Ingredient::whereIn('ingredient_id', $ids)->get()->keyBy('ingredient_id');
        $hasUnavailableIngredient = $rows->contains(function ($row) use ($catalog): bool {
            $ingredient = $catalog->get((int) ($row['ingredient_id'] ?? 0));
            return !$ingredient || $ingredient->is_discontinued || $ingredient->approval_status !== 'approved'
                || !in_array($ingredient->quantity_unit, ['g', 'ml'], true)
                || !in_array($ingredient->preparation_basis, ['input_weight', 'edible_weight'], true)
                || ($ingredient->preparation_basis === 'edible_weight' && (float) $ingredient->yield_percent <= 0);
        });
        if ($hasUnavailableIngredient) {
            throw ValidationException::withMessages(['recipe' => $english
                ? 'The dish contains ingredients that do not exist in inventory.'
                : 'Món ăn có nguyên liệu không tồn tại trong kho']);
        }
        $issues = [];
        if ($rows->isEmpty() || count(array_unique($ids)) !== count($ids)) $issues[] = $english ? 'Every ingredient must exist exactly once in the catalog.' : 'Mỗi nguyên liệu phải có trong Kho và chỉ xuất hiện một lần trong công thức.';
        foreach ($rows as $row) {
            $ingredient = $catalog->get((int) $row['ingredient_id']);
            $q = $row['quantities'] ?? [];
            if (!$ingredient) $issues[] = ($english ? 'Ingredient missing from Inventory: ' : 'Nguyên liệu chưa có trong Kho: ') . ($row[$english ? 'name_en' : 'name_vi'] ?? $row['name_vi'] ?? $row['name_en'] ?? '');
            if (!$ingredient || $ingredient->is_discontinued || $ingredient->approval_status !== 'approved' || !in_array($ingredient->quantity_unit, ['g', 'ml'], true)) $issues[] = $english ? 'Ingredient is pending approval or missing a standard unit.' : 'Nguyên liệu chưa được duyệt hoặc chưa có đơn vị chuẩn.';
            if (!$ingredient || !in_array($ingredient->preparation_basis, ['input_weight', 'edible_weight'], true)
                || ($ingredient->preparation_basis === 'edible_weight' && (!is_numeric($ingredient->yield_percent) || (float) $ingredient->yield_percent <= 0 || (float) $ingredient->yield_percent > 100))) {
                $issues[] = $english ? 'Ingredient preparation basis or edible yield is not confirmed.' : 'Chưa xác nhận cơ sở cân hoặc tỷ lệ phần ăn được của nguyên liệu.';
            }
            if (!$ingredient || ($q['unit'] ?? null) !== $ingredient->quantity_unit || !is_numeric($q['standard'] ?? null) || (float) $q['standard'] <= 0) $issues[] = $english ? 'Every ingredient needs a positive standard-serving amount in g/ml.' : 'Mỗi nguyên liệu cần lượng dương cho một khẩu phần chuẩn theo g/ml.';
            if ($q && (!is_numeric($q['low'] ?? null) || !is_numeric($q['high'] ?? null) || (float) $q['low'] > (float) $q['standard'] || (float) $q['standard'] > (float) $q['high'])) $issues[] = $english ? 'Portion amounts must satisfy low ≤ standard ≤ high.' : 'Lượng các cỡ khẩu phần phải thỏa mãn ít ≤ chuẩn ≤ nhiều.';
        }
        if ($issues) throw ValidationException::withMessages(['recipe' => array_values(array_unique($issues))]);
        $budgetService = app(\App\Services\DishRecipeBudget::class);
        $budgetService->assertAffordable($budgetService->evaluate($snapshot['ingredients'], $snapshot['price_profile'] ?? []), $sourceLanguage);
        $language = $snapshot['language'] ?? ($english ? 'en' : 'vi');
        $contentEnglish = $language === 'en';
        $image = (string) ($snapshot['image_url'] ?? '');
        $imagePath = public_path('dishes/' . basename($image));
        if ($image === '' || basename($image) !== $image || basename($image) === '00.jpg' || !is_file($imagePath) || !@getimagesize($imagePath)) {
            throw ValidationException::withMessages(['image' => $english ? 'Upload a dish photo before creating the dish.' : 'Hãy tải ảnh món ăn trước khi tạo món.']);
        }
        \Illuminate\Support\Facades\Validator::make($snapshot, [
            'dish_name' => 'nullable|string|max:255', 'dish_name_en' => 'nullable|string|max:255',
            'type_id' => 'required|exists:dish_types,type_id', 'price' => 'required|numeric|gt:0',
            'ingredients' => 'required|array|min:1|max:40',
            'ingredients.*.ingredient_id' => 'required|integer|distinct|exists:ingredients,ingredient_id',
            'ingredients.*.role' => 'required|in:required_replaceable,required_fixed,optional',
        ])->validate();
        $service = app(\App\Services\TieredRecipeService::class);
        $tiered = $this->dishTypeSupportsTieredPortions($snapshot['type_id']);
        $profile = $snapshot['price_profile'] ?? [];
        $config = null;
        $measurements = $rows->mapWithKeys(fn ($row) => [(int) $row['ingredient_id'] => $row['quantities']])->all();
        if ($tiered) {
            $settings = $rows->map(function ($row) use ($catalog) {
                $ingredient = $catalog->get((int) $row['ingredient_id']);
                return ['ingredient_id' => (int) $row['ingredient_id'], 'category' => $row['quantity_category'] ?? $ingredient->quantity_category,
                    'unit' => $ingredient->quantity_unit, 'fixed_stock_quantity' => $row['quantities']['standard']];
            })->all();
            $config = $this->validateTieredRecipePayload(json_encode([
                ...$profile, 'quantities' => $settings, 'measurements' => $measurements,
            ]), $ids, $service, $language);
            $service->validateFixedIngredientCost($config['fixed_cost'], collect($config['normalized'])->contains(fn ($row) => !$row['is_variable']), $language);
            if ((float) $snapshot['price'] !== (float) $config['prices']['standard']) {
                throw ValidationException::withMessages(['price' => $english ? 'Price must match the standard portion.' : 'Giá món phải khớp khẩu phần vừa.']);
            }
        } else {
            if (!in_array((float) $snapshot['price'], [15000.0, 30000.0, 40000.0], true)) {
                throw ValidationException::withMessages(['price' => $english ? 'Select a supported fixed price.' : 'Hãy chọn mức giá cố định hợp lệ.']);
            }
            foreach ($measurements as $q) {
                if ((float) $q['low'] !== (float) $q['standard'] || (float) $q['standard'] !== (float) $q['high']) {
                    throw ValidationException::withMessages(['recipe' => $english ? 'Fixed-price dishes use the same amount at every size.' : 'Món giá cố định dùng cùng lượng ở cả ba cỡ.']);
                }
            }
        }
        $targetKeys = $sourceLanguage === 'en' ? ['dish_name', 'ingredients_text', 'instructions'] : ['dish_name_en', 'ingredients_text_en', 'instructions_en'];
        if (collect($targetKeys)->contains(fn ($key) => !trim((string) ($snapshot[$key] ?? '')))) {
            try {
                $translation = app(\App\Services\DishAiDraftCache::class)->remember('translation', [
                    $snapshot[$sourceKeys[0]], $snapshot[$sourceKeys[1]], $snapshot[$sourceKeys[2]], $sourceLanguage,
                ], function () use ($snapshot, $sourceKeys, $sourceLanguage) {
                    $result = app(GeminiChatbotService::class)->translateDishContent($snapshot[$sourceKeys[0]], $snapshot[$sourceKeys[1]], $snapshot[$sourceKeys[2]], $sourceLanguage);
                    foreach (['dish_name', 'ingredients', 'recipe_instructions'] as $field) {
                        if (!trim((string) ($result[$field] ?? ''))) throw new \RuntimeException('The dish translation is incomplete.');
                    }
                    return $result;
                });
                $snapshot[$targetKeys[0]] = $translation['dish_name'];
                $snapshot[$targetKeys[1]] = $translation['ingredients'];
                $snapshot[$targetKeys[2]] = $translation['recipe_instructions'];
                $translationAdded = true;
            } catch (\Throwable $exception) {
                report($exception);
                return response()->json(['code' => 'translation_unavailable', 'message' => $english
                    ? 'Translation is unavailable. The draft is retained and the dish has not been created.'
                    : 'Chưa thể dịch nội dung. Bản nháp vẫn được giữ và món chưa được tạo.'], 503);
            }
        }
        \Illuminate\Support\Facades\Validator::make($snapshot, ['dish_name' => 'required|string|max:255', 'dish_name_en' => 'required|string|max:255'])->validate();
        if ($this->hasDuplicateDishName($snapshot['dish_name'], (int) $id)) return $this->dishNameDuplicateResponse();
        app(\App\Services\DishAiDraftCache::class)->remember('name-review', [$snapshot[$contentEnglish ? 'dish_name_en' : 'dish_name'], $language], function () use ($snapshot, $contentEnglish, $language) {
            app(ContentModerationService::class)->requireAppropriateName($snapshot[$contentEnglish ? 'dish_name_en' : 'dish_name'], 'dish_name', $language);
            return ['valid' => true];
        });
        $this->validateRecipeInstructions($snapshot[$contentEnglish ? 'instructions_en' : 'instructions'], $language);
        $analysis = app(\App\Services\DishAiDraftCache::class)->remember('analysis', [
            trim($snapshot[$contentEnglish ? 'dish_name_en' : 'dish_name']), $language, hash_file('sha256', $imagePath),
        ], fn () => app(GeminiChatbotService::class)->analyzeDishIngredients(
            $snapshot[$contentEnglish ? 'dish_name_en' : 'dish_name'],
            new \Illuminate\Http\UploadedFile($imagePath, basename($image), 'image/jpeg', null, true), $language,
            $catalog->values()->map(fn ($ingredient) => ['ingredient_id' => (int) $ingredient->ingredient_id,
                'name_vi' => $ingredient->ingredient_name_vi, 'name_en' => $ingredient->ingredient_name])->all()
        ));
        if (empty($analysis['valid'])) {
            throw ValidationException::withMessages(['image' => $english ? 'The dish name or photo is invalid. Check both before creating the dish.' : 'Tên hoặc hình ảnh món không hợp lệ. Hãy kiểm tra trước khi tạo món.']);
        }


        $publishedVersion = (int) $version;
        DB::transaction(function () use ($draft, $snapshot, $rows, $request, $id, $service, $tiered, $config, $ids, $measurements, $language, $translationAdded, &$publishedVersion) {
            // Use the same name-check lock as ordinary creation, including concurrent draft approvals.
            DB::table('dish_types')->orderBy('type_id')->lockForUpdate()->first();
            if ($this->hasDuplicateDishName($snapshot['dish_name'], (int) $id)) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException($this->dishNameDuplicateResponse());
            }
            $dish = Dish::query()->lockForUpdate()->findOrFail($id);
            $this->assertDishHiddenForEdit($dish, $request);
            $lockedDraft = \App\Models\DishRecipeVersion::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            if ($lockedDraft->status !== 'draft') abort(409);
            // Recheck the catalog while holding the same locks used for persistence.
            $lockedIngredients = Ingredient::whereIn('ingredient_id', $ids)->orderBy('ingredient_id')->lockForUpdate()->get();
            if ($lockedIngredients->count() !== count($ids) || $lockedIngredients->contains(fn ($ingredient) => $ingredient->approval_status !== 'approved' || $ingredient->is_discontinued)) {
                throw ValidationException::withMessages(['ingredients' => $language === 'en' ? 'The ingredient catalog changed. Reopen the draft.' : 'Danh mục nguyên liệu đã thay đổi. Hãy mở lại bản nháp.']);
            }
            $dish->update([
                'dish_name' => $snapshot['dish_name'], 'dish_name_en' => $snapshot['dish_name_en'] ?? '',
                'type_id' => $snapshot['type_id'], 'price' => $snapshot['price'],
                'ingredients' => $snapshot['ingredients_text'] ?? '', 'ingredients_en' => $snapshot['ingredients_text_en'] ?? '',
                'recipe_instructions' => $snapshot['instructions'] ?? '', 'recipe_instructions_en' => $snapshot['instructions_en'] ?? '',
                ...(!empty($snapshot['image_url']) ? ['image_url' => $snapshot['image_url']] : []),
            ]);
            DishIngredientRule::where('dish_id', $id)->delete();
            \App\Models\DishRecipeMeasurement::where('dish_id', $id)->delete();
            foreach ($rows->values() as $index => $row) {
                $ingredientId = (int) $row['ingredient_id']; $q = $row['quantities'];
                DishIngredientRule::create(['dish_id' => $id, 'ingredient_id' => $ingredientId, 'role' => $row['role'], 'slot_key' => 'ingredient_' . $ingredientId, 'sort_order' => $index]);
            }
            if ($tiered) {
                $service->persist($dish, $config['input'], $ids, $config['group'], $config['prices'], $config['normalized'], $config['measurements'], $config['margin'], $config['tax'], $config['fixed_cost']);
            } else {
                $service->persistFixedPriceDish($dish, $ids, (int) $snapshot['price'], array_map(fn ($q) => $q['standard'], $measurements), $language);
            }
            $dish->is_active = false;
            $dish->save();
            \App\Models\DishRecipeVersion::where('dish_id', $id)->where('status', 'published')->update(['status' => 'superseded']);
            if ($translationAdded) {
                // Keep the saved source-language draft immutable; retain the bilingual creation as a new revision.
                $publishedVersion = (int) \App\Models\DishRecipeVersion::where('dish_id', $id)->max('version') + 1;
                $draft->update(['status' => 'superseded']);
                \App\Models\DishRecipeVersion::create(['dish_id' => $id, 'version' => $publishedVersion, 'status' => 'published',
                    'snapshot' => $snapshot, 'created_by' => $request->user()?->getAuthIdentifier(),
                    'published_by' => $request->user()?->getAuthIdentifier(), 'published_at' => now()]);
            } else {
                $draft->update(['status' => 'published', 'published_by' => $request->user()?->getAuthIdentifier(), 'published_at' => now()]);
            }
        });
        return response()->json(['success' => true, 'dish_id' => (int) $id, 'version' => $publishedVersion, 'is_active' => false]);
    }

    private function assertWinningDishCompleted(int $dishId): void
    {
        if (DB::table('admin_dish_suggestions')->where('dish_id', $dishId)->where('status', 'pending')->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'dish_id' => 'Hãy hoàn thiện món trúng giải trong mục đề xuất trước khi đưa ra bán.',
            ]);
        }
    }

    private function recordEditedRecipeRevision(Dish $dish, array $categories): void
    {
        if (!\App\Models\DishRecipeVersion::where('dish_id', $dish->dish_id)->where('status', 'published')->exists()) return;
        $measurements = $dish->recipeMeasurements()->get()->keyBy('ingredient_id');
        $rows = $dish->ingredientRules()->with('ingredient')->orderBy('sort_order')->get()->map(function ($rule) use ($measurements, $categories) {
            $amount = $measurements->get($rule->ingredient_id);
            return ['ingredient_id' => (int) $rule->ingredient_id, 'role' => $rule->role,
                'name_vi' => $rule->ingredient->ingredient_name_vi, 'name_en' => $rule->ingredient->ingredient_name,
                'quantity_category' => $categories[$rule->ingredient_id]['category'] ?? 'fixed',
                'quantities' => ['unit' => $amount?->quantity_unit, 'is_variable' => (bool) $amount?->is_variable,
                    'low' => $amount?->quantity_low, 'standard' => $amount?->quantity_standard, 'high' => $amount?->quantity_high]];
        })->all();
        $profile = $dish->priceProfile()->first();
        $snapshot = ['dish_id' => $dish->dish_id, 'dish_name' => $dish->dish_name, 'dish_name_en' => $dish->dish_name_en,
            'type_id' => $dish->type_id, 'price' => $dish->price, 'image_url' => $dish->image_url,
            'ingredients_text' => $dish->ingredients, 'ingredients_text_en' => $dish->ingredients_en,
            'instructions' => $dish->recipe_instructions, 'instructions_en' => $dish->recipe_instructions_en, 'ingredients' => $rows,
            'price_profile' => $profile ? ['price_group' => $profile->price_group,
                'prices' => ['low' => $profile->price_low, 'standard' => $profile->price_standard, 'high' => $profile->price_high],
                'minimum_gross_margin_percent' => $profile->minimum_gross_margin_percent,
                'tax_percent_included' => $profile->tax_percent_included, 'fixed_cost_per_serving' => $profile->fixed_cost_per_serving] : null];
        $version = (int) \App\Models\DishRecipeVersion::where('dish_id', $dish->dish_id)->max('version') + 1;
        \App\Models\DishRecipeVersion::where('dish_id', $dish->dish_id)->where('status', 'published')->update(['status' => 'superseded']);
        \App\Models\DishRecipeVersion::create(['dish_id' => $dish->dish_id, 'version' => $version, 'status' => 'published',
            'snapshot' => $snapshot, 'created_by' => auth()->id(), 'published_by' => auth()->id(), 'published_at' => now()]);
    }

    private function assertDishFormallyCreated(Dish $dish): void
    {
        if (!\App\Models\DishRecipeVersion::where('dish_id', $dish->dish_id)->where('status', 'published')->exists()) {
            throw ValidationException::withMessages(['dish' => \App\Support\PreferredLanguage::fromRequest(request()) === 'en'
                ? 'Create this draft dish before showing, hiding or deleting it.'
                : 'Món đang là bản nháp chưa duyệt. Hãy tạo món chính thức trước khi ẩn, hiện hoặc xóa.']);
        }
    }

    private function assertDishReadyToSell(Dish $dish): void
    {
        $english = \App\Support\PreferredLanguage::fromRequest(request()) === 'en';
        $measurements = $dish->recipeMeasurements()->with('ingredient')->get()->keyBy('ingredient_id');
        $rules = $dish->ingredientRules()->with('ingredient')->get();
        $issues = [];
        if ($rules->isEmpty()) $issues[] = $english ? 'Add ingredients and a standard-serving recipe first.' : 'Hãy khai báo nguyên liệu và công thức cho một khẩu phần chuẩn trước.';
        foreach ($rules as $rule) {
            $ingredient = $rule->ingredient;
            $measurement = $measurements->get($rule->ingredient_id);
            $name = $english ? ($ingredient?->ingredient_name ?: $ingredient?->ingredient_key) : ($ingredient?->ingredient_name_vi ?: $ingredient?->ingredient_name ?: $ingredient?->ingredient_key);
            if (!$ingredient || $ingredient->is_discontinued || $ingredient->approval_status !== 'approved') {
                $issues[] = ($english ? 'Ingredient awaiting approval: ' : 'Nguyên liệu chưa được duyệt: ') . $name;
                continue;
            }
            if (!$measurement || !in_array($measurement->quantity_unit, ['g', 'ml'], true)
                || $measurement->quantity_unit !== $ingredient->quantity_unit
                || (float) $measurement->quantity_standard <= 0) {
                $issues[] = ($english ? 'Missing standard-serving amount in g/ml: ' : 'Thiếu lượng cho một khẩu phần chuẩn theo g/ml: ') . $name;
                continue;
            }
            $available = app(\App\Services\InventoryLedgerService::class)->availableStockQuantity((int) $ingredient->ingredient_id);
            if ($available + 0.0005 < (float) $measurement->quantity_standard) {
                $issues[] = ($english ? 'Less than one standard serving is available for: ' : 'Tồn khả dụng chưa đủ một khẩu phần chuẩn cho: ') . $name;
            }
        }
        if ($issues) throw \Illuminate\Validation\ValidationException::withMessages(['dish' => $issues]);
    }

    private function assertDishHiddenBeforeDeletion(Dish $dish): void
    {
        if ($dish->is_active) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'success' => false, 'code' => 'dish_must_be_hidden',
                'message' => \App\Support\PreferredLanguage::fromRequest(request()) === 'en'
                    ? 'Please hide the dish before deleting it.' : 'Vui lòng cho ẩn món trước khi xóa',
            ], 409));
        }
    }

    public function deleteDish($id)
    {
        $english = \App\Support\PreferredLanguage::fromRequest(request()) === 'en';
        $dish = Dish::find($id);
        if (!$dish) return response()->json(['success'=>false, 'code'=>'dish_not_found',
            'message'=>$english ? 'Dish not found.' : 'Không tìm thấy món ăn.'], 404);
        $this->assertDishHiddenBeforeDeletion($dish);
        $this->assertDishFormallyCreated($dish);

        return DB::transaction(function () use ($id, $english) {
            $orders = \App\Models\Order::whereHas('items', fn ($items) => $items->where('dish_id', $id))
                ->orderBy('order_id')->lockForUpdate()->get();
            $dish = Dish::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->assertDishHiddenBeforeDeletion($dish);
            $this->assertDishFormallyCreated($dish);
            foreach ($orders as $order) {
                $delivery = $order->delivery;
                $bookings = $order->bookings;
                $closed = $delivery
                    ? in_array($delivery->delivery_status, ['completed','cancelled','rejected'], true)
                    : ($bookings->isNotEmpty() && $bookings->every(fn ($booking) => in_array($booking->booking_status, ['completed','cancelled','rejected','no_show','compensated'], true)));
                if (!$closed) return response()->json(['success'=>false, 'code'=>'dish_has_open_orders',
                    'message'=>$english ? 'This dish has orders that have not been fully resolved.' : 'Món ăn còn đơn hàng chưa giải quyết xong.'], 409);
            }
            $ingredientIds = $dish->ingredientRules()->pluck('ingredient_id')->all();
            $dish->is_bestseller = false;
            $dish->save();
            $dish->delete();
            app(DishIngredientAvailabilityService::class)->syncForIngredientIds($ingredientIds);
            return response()->json(['success'=>true, 'message'=>$english ? 'Dish deleted successfully.' : 'Đã xóa món ăn thành công!']);
        });
    }
}
