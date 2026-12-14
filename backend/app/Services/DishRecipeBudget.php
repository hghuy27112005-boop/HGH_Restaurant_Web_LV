<?php
namespace App\Services;

use App\Models\Ingredient;
use App\Support\StockDecimal as D;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Planning costs use configured catalog prices, never fabricated prices or an AI total. */
class DishRecipeBudget
{
    public function evaluate(array $rows, array $pricing = []): array
    {
        Validator::make(['ingredients'=>$rows,'pricing'=>$pricing], [
            'ingredients'=>'array|max:40','ingredients.*'=>'array','ingredients.*.ingredient_id'=>'nullable|integer',
            'ingredients.*.quantity_category'=>'nullable|in:fixed,starch,protein,mushroom,other',
            'ingredients.*.quantities'=>'nullable|array','ingredients.*.quantities.unit'=>'nullable|string|max:12',
            'ingredients.*.quantities.low'=>'nullable|numeric|gt:0|max:99999999.99',
            'ingredients.*.quantities.standard'=>'nullable|numeric|gt:0|max:99999999.99',
            'ingredients.*.quantities.high'=>'nullable|numeric|gt:0|max:99999999.99',
            'pricing.prices'=>'nullable|array','pricing.prices.*'=>'nullable|numeric|gt:0|max:999999999999',
            'pricing.minimum_gross_margin_percent'=>'nullable|numeric|between:0,90',
            'pricing.tax_percent_included'=>'nullable|numeric|between:0,100',
            'pricing.fixed_cost_per_serving'=>'nullable|numeric|min:0|max:999999999999',
        ])->validate();
        $catalog = Ingredient::whereIn('ingredient_id',collect($rows)->pluck('ingredient_id')->filter())->get()->keyBy('ingredient_id');
        $lines = [];
        foreach ($rows as $row) {
            $i = $catalog->get($row['ingredient_id'] ?? 0);
            $unit = $row['quantities']['unit'] ?? null;
            $cost = $i?->cost_per_unit;
            $validCost = $cost !== null && D::cmp($cost,0) > 0 && in_array($unit,['g','ml'],true) && $unit === $i?->quantity_unit;
            $yield = $i?->preparation_basis === 'edible_weight' ? $i->yield_percent : '100';
            if ($yield === null || D::cmp($yield,0) <= 0 || D::cmp($yield,100) > 0) $validCost = false;
            $amounts = [];
            foreach (['low','standard','high'] as $tier) {
                $q = $row['quantities'][$tier] ?? null;
                $amounts[$tier] = $validCost && $q !== null ? D::mul(D::div(D::mul($q,100,8),$yield,8),$cost,6) : null;
            }
            $lines[] = ['ingredient_id'=>$i?->ingredient_id,'name_vi'=>$i?->ingredient_name_vi ?? $row['name_vi'] ?? '',
                'name_en'=>$i?->ingredient_name ?? $row['name_en'] ?? '', 'unit'=>$unit,'cost_per_unit'=>$validCost ? $cost : null,
                'fixed'=>($pricing['price_group'] ?? '') === 'fixed' || ($row['quantity_category'] ?? $i?->quantity_category) === 'fixed'
                    || (array_key_exists('is_variable', $row['quantities'] ?? []) && !$row['quantities']['is_variable']),
                'quantities'=>$row['quantities'] ?? [],'costs'=>$amounts];
        }
        $tiers = [];
        foreach (['low','standard','high'] as $tier) {
            $fixed = '0'; $variable = '0'; $missing = [];
            foreach ($lines as $line) {
                if ($line['costs'][$tier] === null) { $missing[] = ['name_vi'=>$line['name_vi'],'name_en'=>$line['name_en']]; continue; }
                if ($line['fixed']) $fixed = D::add($fixed,$line['costs'][$tier],6);
                else $variable = D::add($variable,$line['costs'][$tier],6);
            }
            $price = $pricing['prices'][$tier] ?? null;
            $configured = $pricing['fixed_cost_per_serving'] ?? null;
            $completePricing = $price !== null && $configured !== null && isset($pricing['minimum_gross_margin_percent'],$pricing['tax_percent_included']);
            $budget = $completePricing ? D::mul(D::div($price,D::add(1,D::div($pricing['tax_percent_included'],100,8),8),8),D::sub(1,D::div($pricing['minimum_gross_margin_percent'],100,8),8),6) : null;
            // Configured fixed ingredient cost is a floor, not an extra duplicate charge.
            $chargedFixed = D::max($fixed,$configured ?? 0);
            $known = D::add($variable,$chargedFixed,6);
            $complete = count($lines) > 0 && !$missing && $completePricing;
            $over = $budget === null ? null : D::max(0,D::sub($known,$budget,6));
            $tiers[$tier] = ['price'=>$price,'budget'=>$budget === null ? null : D::value($budget,2),
                'ingredient_cost'=>$missing ? null : D::value(D::add($fixed,$variable,6),2),
                'fixed_ingredient_cost'=>D::value($fixed,2),'configured_fixed_cost'=>$configured,'evaluated_cost'=>D::value($known,2),
                'over_budget'=>$over === null ? null : D::value($over,2),'missing'=>$missing,
                'evaluated_cost_precise'=>$missing ? null : D::value($known,6), 'budget_precise'=>$budget,
                'status'=>!$complete ? 'incomplete' : (D::cmp($over,0)>0 ? 'exceeded' : 'within')];
        }
        return ['tiers'=>$tiers,'ingredients'=>$lines];
    }

    public function exceededMessage(array $report, string $language): ?string
    {
        $labels = $language === 'en' ? ['low'=>'Small','standard'=>'Medium','high'=>'Large'] : ['low'=>'Nhỏ','standard'=>'Vừa','high'=>'Lớn'];
        $tiers = [];
        foreach ($report['tiers'] as $tier=>$row) if ($row['status'] === 'exceeded') $tiers[] = $labels[$tier];
        return $tiers ? ($language === 'en' ? 'Ingredient quantities exceed the budget for these portion sizes: ' : 'Định lượng nguyên liệu đang vượt ngân sách ở các mức giá: ').implode(', ',$tiers) : null;
    }

    public function assertAffordable(array $report, string $language): void
    {
        $errors = [];
        if ($message = $this->exceededMessage($report,$language)) $errors[] = $message;
        if (collect($report['tiers'])->contains(fn ($row) => $row['status'] === 'incomplete')) {
            $errors[] = $language === 'en' ? 'Insufficient costs, quantities or pricing to check the budget.' : 'Thiếu giá vốn, định lượng hoặc cấu hình giá để kiểm tra ngân sách.';
        }
        if ($errors) throw ValidationException::withMessages(['recipe_budget'=>$errors]);
    }
}
