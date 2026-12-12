<?php

namespace App\Services;

use App\Models\Ingredient;

class DraftIngredientResolver
{
    /** Resolve against the current catalog without creating ingredients or dropping draft rows. */
    public function resolve(array $rows): array
    {
        $catalog = Ingredient::all();
        $byId = $catalog->keyBy('ingredient_id');
        $names = [];
        foreach ($catalog as $ingredient) {
            foreach ([$ingredient->ingredient_name_vi, $ingredient->ingredient_name, ...($ingredient->aliases ?? [])] as $name) {
                $key = $this->key((string) $name);
                if ($key !== '') $names[$key][$ingredient->ingredient_id] = $ingredient;
            }
        }
        return array_map(function (array $row) use ($byId, $names): array {
            $ingredient = $byId->get((int) ($row['ingredient_id'] ?? 0));
            if (!$ingredient && empty($row['ingredient_id'])) {
                $matches = [];
                foreach (['name_vi', 'name_en'] as $field) {
                    foreach ($names[$this->key((string) ($row[$field] ?? ''))] ?? [] as $id => $match) $matches[$id] = $match;
                }
                if (count($matches) === 1) $ingredient = reset($matches);
            }
            if (!$ingredient) return [...$row, 'ingredient_id' => null, 'approval_status' => 'pending'];
            return [...$row,
                'ingredient_id' => (int) $ingredient->ingredient_id,
                'name_vi' => $ingredient->ingredient_name_vi, 'name_en' => $ingredient->ingredient_name,
                'approval_status' => $ingredient->approval_status, 'is_discontinued' => $ingredient->is_discontinued,
                'quantity_unit' => $ingredient->quantity_unit, 'stock_quantity_unit' => $ingredient->quantity_unit,
                'quantity_category' => $row['quantity_category'] ?? $ingredient->quantity_category, 'cost_per_unit' => $ingredient->cost_per_unit,
                'quantity_step' => $ingredient->quantity_step, 'stock_settings_locked' => $ingredient->hasStockSettings(),
                'preparation_basis' => $ingredient->preparation_basis, 'yield_percent' => $ingredient->yield_percent,
            ];
        }, $rows);
    }

    private function key(string $name): string
    {
        if (class_exists(\Normalizer::class)) $name = \Normalizer::normalize($name, \Normalizer::FORM_C);
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }
}
