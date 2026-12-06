<?php

namespace App\Services;

use App\Models\Dish;
use App\Models\DishPriceProfile;
use App\Models\DishRecipeMeasurement;
use App\Models\Ingredient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TieredRecipeService
{
    public const PRICE_GROUPS = [
        'small' => ['low' => 12000, 'standard' => 15000, 'high' => 20000],
        'medium' => ['low' => 25000, 'standard' => 30000, 'high' => 40000],
        'large' => ['low' => 35000, 'standard' => 40000, 'high' => 50000],
    ];

    public function validateAndNormalize(array $input, array $ingredientIds, string $language = 'vi', bool $preserveStoredPricing = false): array
    {
        $finiteNumber = static function ($attribute, $value, $fail): void {
            if (!is_numeric($value) || !is_finite((float) $value)) {
                $fail('validation.numeric')->translate();
            }
        };
        Validator::make($input, [
            'pricing.price_group' => 'required|in:small,medium,large',
            'pricing.prices' => 'required|array:low,standard,high|required_array_keys:low,standard,high',
            'pricing.prices.*' => ['required', 'integer', 'min:1'],
            'pricing.minimum_gross_margin_percent' => ['required', 'numeric', $finiteNumber, $preserveStoredPricing ? 'between:0,90' : 'between:5,20'],
            'pricing.tax_percent_included' => ['required', 'numeric', $finiteNumber, $preserveStoredPricing ? 'between:0,100' : 'between:0,10'],
            'pricing.fixed_cost_per_serving' => ['required', 'numeric', $finiteNumber, 'min:0'],
            'quantities' => 'required|array|min:1|max:40',
            'quantities.*' => 'required|array',
            'quantities.*.ingredient_id' => 'required|integer|distinct',
            'quantities.*.category' => 'required|in:fixed,starch,protein,mushroom,other',
            'quantities.*.unit' => 'nullable|string|max:12',
            'quantities.*.fixed_stock_quantity' => ['nullable', 'numeric', $finiteNumber, 'gt:0', 'max:99999999.99'],
            'quantities.*.standard_quantity' => ['nullable', 'numeric', $finiteNumber, 'gt:0', 'max:99999999.99'],
            'quantities.*.cost_per_unit' => ['nullable', 'numeric', $finiteNumber, 'between:0,99999999.9999'],
            'quantities.*.step' => ['nullable', 'numeric', $finiteNumber, 'between:0.01,99999999.99'],
            'quantities.*.minimum_quantity' => ['nullable', 'numeric', $finiteNumber, 'between:0,99999999.99'],
            'quantities.*.maximum_quantity' => ['nullable', 'numeric', $finiteNumber, 'between:0,99999999.99'],
        ])->validate();
        $quantities = collect($input['quantities'] ?? [])->keyBy(fn ($row) => (int) ($row['ingredient_id'] ?? 0));
        if ($quantities->count() !== count($ingredientIds)) {
            throw ValidationException::withMessages(['quantities' => $this->localized($language, 'Định lượng phải khớp danh sách nguyên liệu đã chọn.', 'The quantity settings must match the selected ingredients.')]);
        }
        $ingredients = Ingredient::whereIn('ingredient_id', $ingredientIds)->withExists(['dishRules', 'stocks'])->get()->keyBy('ingredient_id');
        $normalized = [];
        $variableInputs = [];

        foreach ($ingredientIds as $id) {
            $ingredient = $ingredients->get((int) $id);
            $row = $quantities->get((int) $id);
            if (!$ingredient || !$row) {
                throw ValidationException::withMessages(['quantities' => $this->localized($language, 'Mỗi nguyên liệu cần được phân loại và có dữ liệu định lượng.', 'Classify every ingredient and provide its quantity settings.')]);
            }
            $category = $row['category'] ?? 'fixed';
            if (!in_array($category, ['fixed', 'starch', 'protein', 'mushroom', 'other'], true)) {
                throw ValidationException::withMessages(['quantities' => $this->localized($language, 'Nhóm nguyên liệu không hợp lệ.', 'The ingredient category is invalid.')]);
            }
            $unit = trim((string) ($row['unit'] ?? $ingredient->quantity_unit ?? ''));
            $cost = (float) ($row['cost_per_unit'] ?? 0);
            $step = (float) ($row['step'] ?? ($category === 'fixed' ? 1 : 0));
            $minimum = isset($row['minimum_quantity']) ? (float) $row['minimum_quantity'] : null;
            $maximum = isset($row['maximum_quantity']) ? (float) $row['maximum_quantity'] : null;
            if (!$preserveStoredPricing && $ingredient->hasStockSettings()) {
                $category = $ingredient->quantity_category;
                $unit = $ingredient->quantity_unit ?: '';
                $cost = (float) $ingredient->cost_per_unit;
                $step = (float) ($ingredient->quantity_step ?? 1);
            }
            $isVariable = $category !== 'fixed';
            if (!in_array($unit, ['g', 'ml'], true) || $ingredient->quantity_unit !== $unit) {
                throw ValidationException::withMessages(['quantities' => $this->localized(
                    $language,
                    'Nguyên liệu phải được duyệt loại rắn/lỏng và đơn vị tồn chuẩn g/ml trước khi lập định lượng.',
                    'Approve the ingredient as solid/liquid with standard stock unit g/ml before setting recipe quantities.'
                )]);
            }
            $fixedQuantity = $row['fixed_stock_quantity'] ?? $row['standard_quantity'] ?? null;
            if (!$isVariable && (!is_numeric($fixedQuantity) || !is_finite((float) $fixedQuantity) || (float) $fixedQuantity <= 0)) {
                throw ValidationException::withMessages(['quantities' => $this->localized(
                    $language,
                    'Nhập lượng dùng dương theo g/ml cho một khẩu phần chuẩn.',
                    'Enter a positive g/ml amount per standard serving.'
                )]);
            }
            if ($isVariable) {
                $variableInputs[] = ['ingredient_id' => (int) $id, 'name' => $ingredient->ingredient_name_vi ?: $ingredient->ingredient_name ?: $ingredient->ingredient_key, 'category' => $category, 'unit' => $unit, 'cost_per_unit' => $cost, 'step' => $step, 'minimum_quantity' => $minimum, 'maximum_quantity' => $maximum];
            }
            $normalized[(int) $id] = ['ingredient_id' => (int) $id, 'is_variable' => $isVariable, 'category' => $category, 'quantity_unit' => $unit, 'fixed_quantity' => $isVariable ? null : round((float) $fixedQuantity, 2), 'cost_per_unit' => $cost, 'step' => $step, 'minimum_quantity' => $minimum, 'maximum_quantity' => $maximum];
        }

        $profile = $input['pricing'];
        $prices = $profile['prices'];
        $group = (string) ($profile['price_group'] ?? '');
        if (!isset(self::PRICE_GROUPS[$group]) || collect(['low', 'standard', 'high'])->contains(fn ($tier) => (int) ($prices[$tier] ?? 0) !== self::PRICE_GROUPS[$group][$tier])) {
            throw ValidationException::withMessages(['pricing.price_group' => $this->localized($language, 'Các mức giá phải khớp nhóm giá đã chọn.', 'The prices must match the selected price group.')]);
        }
        if (!($prices['low'] < $prices['standard'] && $prices['standard'] < $prices['high'])) {
            throw ValidationException::withMessages(['pricing.prices' => $this->localized($language, 'Ba mức giá phải tăng dần.', 'The three prices must increase from low to high.')]);
        }
        $margin = (float) ($profile['minimum_gross_margin_percent'] ?? 10);
        $tax = (float) ($profile['tax_percent_included'] ?? 0);
        $fixedCost = (float) $profile['fixed_cost_per_serving'];
        $budgets = [];
        foreach (['low', 'standard', 'high'] as $tier) {
            $priceExTax = (float) $prices[$tier] / (1 + $tax / 100);
            $profitFloor = $priceExTax * $margin / 100;
            $budget = $priceExTax - $profitFloor - $fixedCost;
            $budgets[$tier] = round(max(0, $budget), 2);
        }

        return ['quantities' => $normalized, 'variable_ingredients' => $variableInputs, 'fixed_cost' => round($fixedCost, 2), 'budgets' => $budgets, 'pricing' => $profile];
    }

    public function validateFixedIngredientCost(float $cost, bool $hasFixedIngredients, string $language): void
    {
        if ($cost === 0.0 && !$hasFixedIngredients) {
            return;
        }

        if (!is_finite($cost) || $cost < 1000 || $cost > 10000) {
            throw ValidationException::withMessages(['fixed_cost_per_serving' => $this->localized(
                $language,
                'Chi phí nguyên liệu cố định mỗi phần phải từ 1.000đ đến 10.000đ.',
                'The fixed ingredient cost per serving must be between 1,000 and 10,000 VND.'
            )]);
        }
    }

    public function validateConfirmedServingQuantities(array $measurements, array $normalized, string $language = 'vi'): array
    {
        $expectedIds = collect($normalized)->keys()->map(fn ($id) => (int) $id)->sort()->values()->all();
        $receivedIds = collect($measurements)->keys()->map(fn ($id) => (int) $id)->sort()->values()->all();
        if ($expectedIds !== $receivedIds || count($measurements) !== count($expectedIds)) {
            throw ValidationException::withMessages(['measurements' => $this->localized(
                $language,
                'Nhập định lượng cho đúng một lần với mọi nguyên liệu đã chọn.',
                'Enter quantities exactly once for every selected ingredient.'
            )]);
        }

        $confirmed = [];
        foreach ($normalized as $id => $settings) {
            $row = $measurements[$id] ?? $measurements[(string) $id] ?? null;
            if (!is_array($row)) {
                throw ValidationException::withMessages(['measurements' => $this->localized($language, 'Thiếu định lượng nguyên liệu.', 'An ingredient quantity is missing.')]);
            }
            if (!in_array($settings['quantity_unit'] ?? null, ['g', 'ml'], true)) {
                throw ValidationException::withMessages(['measurements' => $this->localized($language, 'Đơn vị chuẩn chỉ được là g hoặc ml.', 'The standard unit must be g or ml.')]);
            }
            $values = [];
            foreach (['low', 'standard', 'high'] as $tier) {
                $raw = $row[$tier] ?? null;
                $value = is_numeric($raw) ? (float) $raw : NAN;
                if (!is_finite($value) || $value <= 0 || $value > 99999999.99) {
                    throw ValidationException::withMessages(['measurements' => $this->localized($language, 'Mỗi lượng xác nhận phải là số dương theo g/ml.', 'Every confirmed amount must be a positive number in g/ml.')]);
                }
                $values[$tier] = round($value, 2);
            }
            if ($values['low'] > $values['standard'] || $values['standard'] > $values['high']) {
                throw ValidationException::withMessages(['measurements' => $this->localized($language, 'Lượng cỡ lớn phải bằng hoặc lớn hơn cỡ vừa, và cỡ vừa phải bằng hoặc lớn hơn cỡ nhỏ.', 'High portion quantity must be at least standard, and standard must be at least low.')]);
            }
            if (!$settings['is_variable'] && count(array_unique($values)) !== 1) {
                throw ValidationException::withMessages(['measurements' => $this->localized($language, 'Nguyên liệu cố định phải dùng cùng lượng ở cả ba cỡ.', 'Fixed ingredients must use the same amount for all three sizes.')]);
            }
            $confirmed[(int) $id] = $values;
        }
        return $confirmed;
    }

    /** Validate Gemini's batch suggestions without consulting catalog costs or tier budgets. */
    public function validateAiQuantityDraft(array $suggestions, array $approvedIngredients, string $language = 'vi'): array
    {
        $expected = [];
        foreach ($approvedIngredients as $ingredient) {
            $id = (int) ($ingredient['ingredient_id'] ?? 0);
            $unit = (string) ($ingredient['quantity_unit'] ?? $ingredient['unit'] ?? '');
            if ($id < 1 || !in_array($unit, ['g', 'ml'], true) || isset($expected[$id])) {
                throw ValidationException::withMessages(['quantity_suggestions' => $this->localized($language,
                    'Danh sách nguyên liệu đã duyệt hoặc đơn vị chuẩn không hợp lệ.',
                    'The approved ingredient list or standard unit is invalid.')]);
            }
            $expected[$id] = $unit;
        }
        if (count($suggestions) !== count($expected)) {
            throw ValidationException::withMessages(['quantity_suggestions' => $this->localized($language,
                'AI chưa đề xuất đủ một lần cho mọi nguyên liệu đã duyệt; hãy nhập lượng thủ công.',
                'AI did not suggest a quantity for every approved ingredient; enter amounts manually.')]);
        }

        $validated = [];
        foreach ($suggestions as $row) {
            if (!is_array($row)) {
                throw ValidationException::withMessages(['quantity_suggestions' => $this->localized($language,
                    'Bản nháp định lượng của AI không hợp lệ; hãy nhập lượng thủ công.',
                    'The AI quantity draft is invalid; enter amounts manually.')]);
            }
            $id = filter_var($row['ingredient_id'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || !array_key_exists($id, $expected) || isset($validated[$id])
                || ($row['unit'] ?? null) !== $expected[$id]) {
                throw ValidationException::withMessages(['quantity_suggestions' => $this->localized($language,
                    'AI trả nguyên liệu trùng, không được duyệt hoặc sai đơn vị; hãy nhập lượng thủ công.',
                    'AI returned a duplicate, unapproved, or wrong-unit ingredient; enter amounts manually.')]);
            }
            $values = [];
            foreach (['low', 'standard', 'high'] as $tier) {
                $raw = $row[$tier] ?? null;
                $value = is_numeric($raw) ? (float) $raw : NAN;
                if (!is_finite($value) || $value <= 0 || $value > 99999999.99) {
                    throw ValidationException::withMessages(['quantity_suggestions' => $this->localized($language,
                        'AI đề xuất lượng không dương hoặc vượt giới hạn; hãy nhập lượng thủ công.',
                        'AI suggested a non-positive or out-of-range amount; enter amounts manually.')]);
                }
                $values[$tier] = round($value, 2);
            }
            if ($values['low'] > $values['standard'] || $values['standard'] > $values['high']) {
                throw ValidationException::withMessages(['quantity_suggestions' => $this->localized($language,
                    'Lượng AI đề xuất phải theo thứ tự ít ≤ chuẩn ≤ nhiều; hãy nhập lượng thủ công.',
                    'AI suggestions must follow low ≤ standard ≤ high; enter amounts manually.')]);
            }
            $target = collect($approvedIngredients)->first(fn ($item) => (int) $item['ingredient_id'] === (int) $id);
            if (($target['portion_rule'] ?? 'variable') === 'fixed' && count(array_unique($values)) !== 1) {
                throw ValidationException::withMessages(['quantity_suggestions' => $this->localized($language,
                    'Nguyên liệu/cỡ giá cố định cần cùng lượng ở cả ba cỡ; hãy nhập thủ công.',
                    'Fixed ingredients or price sizes require the same amount at all three tiers; enter amounts manually.')]);
            }
            $validated[$id] = $values;
        }
        if (array_diff_key($expected, $validated)) {
            throw ValidationException::withMessages(['quantity_suggestions' => $this->localized($language,
                'AI chưa đề xuất đủ một lần cho mọi nguyên liệu đã duyệt; hãy nhập lượng thủ công.',
                'AI did not suggest a quantity for every approved ingredient; enter amounts manually.')]);
        }
        ksort($validated);
        return $validated;
    }

    public function persist(Dish $dish, array $input, array $ingredientIds, string $group, array $prices, array $normalized, array $measured, float $margin, float $tax, float $fixedCost): void
    {
        DB::transaction(function () use ($dish, $ingredientIds, $group, $prices, $normalized, $measured, $margin, $tax, $fixedCost): void {
            $catalog = Ingredient::whereIn('ingredient_id', $ingredientIds)->orderBy('ingredient_id')->lockForUpdate()->get()->keyBy('ingredient_id');
            DishPriceProfile::updateOrCreate(['dish_id' => $dish->dish_id], [
                'price_group' => $group, 'price_low' => $prices['low'], 'price_standard' => $prices['standard'], 'price_high' => $prices['high'],
                'minimum_gross_margin_percent' => $margin, 'tax_percent_included' => $tax, 'fixed_cost_per_serving' => $fixedCost,
            ]);
            foreach ($ingredientIds as $id) {
                $settings = $normalized[$id];
                $ingredient = $catalog->get($id);
                if (!$ingredient || (
                    $ingredient->quantity_category !== $settings['category']
                    || $ingredient->quantity_unit !== $settings['quantity_unit']
                    || ($settings['is_variable'] && (
                        (float) $ingredient->cost_per_unit !== $settings['cost_per_unit']
                        || (float) ($ingredient->quantity_step ?? 1) !== $settings['step']))
                )) {
                    throw ValidationException::withMessages(['quantities' => $this->localized(request()->input('language', 'vi'), 'Thông tin kho đã thay đổi. Hãy xác nhận lại nguyên liệu.', 'The stock settings changed. Confirm the ingredients again.')]);
                }
                DishRecipeMeasurement::updateOrCreate(
                    ['dish_id' => $dish->dish_id, 'ingredient_id' => $id],
                    ['quantity_unit' => $settings['quantity_unit'], 'quantity_low' => $measured[$id]['low'], 'quantity_standard' => $measured[$id]['standard'], 'quantity_high' => $measured[$id]['high'], 'minimum_quantity' => $settings['minimum_quantity'], 'maximum_quantity' => $settings['maximum_quantity'], 'unit_cost_snapshot' => $settings['cost_per_unit'] ?: null, 'unit_cost_unit' => $settings['quantity_unit'], 'is_variable' => $settings['is_variable']]
                );
            }
        });
    }

    public function persistFixedPriceDish(Dish $dish, array $ingredientIds, int $price, array $stockQuantities = [], string $language = 'vi'): void
    {
        if (!in_array($price, [15000, 30000, 40000], true)) {
            throw ValidationException::withMessages(['price' => 'Món Nước & chè phải dùng một trong các giá 15.000đ, 30.000đ hoặc 40.000đ.']);
        }

        DB::transaction(function () use ($dish, $ingredientIds, $price, $stockQuantities, $language): void {
            $catalog = Ingredient::whereIn('ingredient_id', $ingredientIds)->orderBy('ingredient_id')->lockForUpdate()->get()->keyBy('ingredient_id');
            DishPriceProfile::updateOrCreate(['dish_id' => $dish->dish_id], [
                'price_group' => 'fixed',
                'price_low' => $price,
                'price_standard' => $price,
                'price_high' => $price,
                'minimum_gross_margin_percent' => 0,
                'tax_percent_included' => 0,
                'fixed_cost_per_serving' => 0,
            ]);

            DishRecipeMeasurement::where('dish_id', $dish->dish_id)
                ->whereNotIn('ingredient_id', $ingredientIds)
                ->delete();
            foreach ($ingredientIds as $id) {
                $ingredient = $catalog->get($id);
                if (!$ingredient) {
                    throw ValidationException::withMessages(['ingredients' => $this->localized($language, 'Nguyên liệu không còn trong danh mục.', 'An ingredient is no longer in the catalog.')]);
                }
                $unit = (string) ($ingredient->quantity_unit ?? '');
                $amount = $stockQuantities[$id] ?? null;
                if (!in_array($unit, ['g', 'ml'], true) || !is_numeric($amount) || !is_finite((float) $amount)
                    || (float) $amount <= 0 || (float) $amount > 99999999.99
                    || abs(round((float) $amount, 2) - (float) $amount) > 0.000001) {
                    throw ValidationException::withMessages(['quantities' => $this->localized($language,
                        'Nhập lượng dùng mỗi suất theo đơn vị kho cho ' . ($ingredient->ingredient_name_vi ?: $ingredient->ingredient_key) . '.',
                        'Enter the amount per serving in the stock unit for ' . ($ingredient->ingredient_name ?: $ingredient->ingredient_key) . '.')]);
                }
                DishRecipeMeasurement::updateOrCreate(
                    ['dish_id' => $dish->dish_id, 'ingredient_id' => $id],
                    [
                        'quantity_unit' => $unit,
                        'quantity_low' => $amount,
                        'quantity_standard' => $amount,
                        'quantity_high' => $amount,
                        'minimum_quantity' => null,
                        'maximum_quantity' => null,
                        'unit_cost_snapshot' => null,
                        'unit_cost_unit' => $unit,
                        'is_variable' => false,
                    ]
                );
            }
        });
    }

    public function orderPricingSnapshot(Dish $dish, string $tier, ?int $legacyCustomizationId, int $userId, string $language = 'vi'): array
    {
        if (!in_array($tier, ['low', 'standard', 'high'], true)) {
            throw ValidationException::withMessages(['price_tier' => $this->localized($language, 'Mức khẩu phần không hợp lệ.', 'The selected portion size is invalid.')]);
        }
        if ($legacyCustomizationId !== null) {
            throw ValidationException::withMessages(['customization_id' => $this->localized(
                $language,
                'Công thức tùy chỉnh hiện không áp dụng khi đặt món. Hãy chọn một trong ba khẩu phần của công thức nhà hàng.',
                'Customer recipe customizations are unavailable for ordering. Choose one of the three restaurant recipe portions.'
            )]);
        }

        $type = $dish->type()->first();
        if ($type && !$type->supports_tiered_portions) {
            if ($tier !== 'standard') {
                throw ValidationException::withMessages(['price_tier' => $this->localized($language, 'Món thuộc loại giá cố định.', 'This dish has a fixed price.')]);
            }
            $measurements = $dish->recipeMeasurements()->with('ingredient')->get();
            $rows = $measurements->map(function ($measurement) use ($language): ?array {
                $ingredient = $measurement->ingredient;
                if (!$ingredient) return null;
                $unit = (string) $measurement->quantity_unit;
                $quantity = (float) $measurement->quantity_standard;
                if (!in_array($unit, ['g', 'ml'], true) || !is_finite($quantity) || $quantity <= 0) {
                    throw ValidationException::withMessages(['ingredients' => $this->localized($language, 'Công thức món chưa có lượng chuẩn dương theo g/ml.', 'The dish recipe is missing a positive standard amount in g/ml.')]);
                }
                return [
                    'ingredient_id' => (int) $measurement->ingredient_id,
                    'name' => $ingredient->ingredient_name_vi ?: $ingredient->ingredient_name ?: $ingredient->ingredient_key,
                    'quantity' => round($quantity, 2),
                    'unit' => $unit,
                    'unit_cost_snapshot' => null,
                ];
            })->filter()->values()->all();
            return ['ingredient_quantities' => $rows, 'price_adjustment' => 0, 'variable_cost' => 0];
        }

        $profile = $dish->priceProfile;
        if (!$profile) {
            return ['ingredient_quantities' => null, 'price_adjustment' => 0, 'variable_cost' => 0];
        }
        $measurements = $dish->recipeMeasurements()->with('ingredient')->get()->keyBy('ingredient_id');
        if ($measurements->isEmpty()) {
            return ['ingredient_quantities' => null, 'price_adjustment' => 0, 'variable_cost' => 0];
        }

        $rows = [];
        $variableCost = 0.0;
        foreach ($measurements as $measurement) {
            $ingredient = $measurement->ingredient;
            if (!$ingredient) continue;
            $isVariable = (bool) $measurement->is_variable;
            $quantity = $isVariable ? (float) $measurement->{'quantity_' . $tier} : (float) $measurement->quantity_standard;
            $unit = (string) $measurement->quantity_unit;
            if (!is_finite($quantity) || $quantity <= 0) {
                throw ValidationException::withMessages(['ingredients' => $this->localized($language, 'Công thức phải có định lượng dương cho mọi nguyên liệu.', 'Every recipe ingredient needs a positive quantity.')]);
            }
            if (!in_array($unit, ['g', 'ml'], true) || $unit !== $ingredient->quantity_unit) {
                throw ValidationException::withMessages(['ingredients' => $this->localized($language, 'Đơn vị công thức phải khớp đơn vị g/ml đã duyệt.', 'Recipe units must match the approved g/ml catalog unit.')]);
            }
            $unitCost = $isVariable ? (float) ($measurement->unit_cost_snapshot ?? 0) : 0.0;
            $variableCost += $quantity * $unitCost;
            $rows[] = [
                'ingredient_id' => (int) $measurement->ingredient_id,
                'name' => $ingredient->ingredient_name_vi ?: $ingredient->ingredient_name ?: $ingredient->ingredient_key,
                'quantity' => round($quantity, 2),
                'unit' => $unit,
                'unit_cost_snapshot' => $isVariable ? $unitCost : null,
            ];
        }

        $price = (float) match ($tier) { 'low' => $profile->price_low, 'high' => $profile->price_high, default => $profile->price_standard };
        $netPrice = $price / (1 + ((float) $profile->tax_percent_included / 100));
        $variableBudget = $netPrice * (1 - ((float) $profile->minimum_gross_margin_percent / 100))
            - (float) ($profile->fixed_cost_per_serving ?? 0);
        if ($variableCost >= $variableBudget - 0.0001) {
            throw ValidationException::withMessages(['ingredients' => $this->localized($language,
                'Chi phí nguyên liệu đã vượt ngưỡng đã cấu hình cho mức giá này.',
                'Ingredient cost exceeds the configured threshold for this price.')]);
        }

        return ['ingredient_quantities' => $rows, 'price_adjustment' => 0, 'variable_cost' => round($variableCost, 2)];
    }

    public function orderQuantitySnapshot(Dish $dish, string $tier, ?int $legacyCustomizationId, int $userId, string $language = 'vi'): ?array
    {
        return $this->orderPricingSnapshot($dish, $tier, $legacyCustomizationId, $userId, $language)['ingredient_quantities'];
    }
    private function localized(string $language, string $vietnamese, string $english): string
    {
        return $language === 'en' ? $english : $vietnamese;
    }
}
