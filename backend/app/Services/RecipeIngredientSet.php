<?php

namespace App\Services;

use App\Models\Ingredient;
use App\Support\IngredientIdentity;
use Illuminate\Support\Str;

class RecipeIngredientSet
{
    private ?array $catalogIndex = null;
    public function fingerprint(array $recipe): string
    {
        return hash('sha256', json_encode($this->normalizedSet($recipe), JSON_UNESCAPED_UNICODE));
    }

    public function normalizedSet(array $recipe): array
    {
        if ($this->catalogIndex === null) {
        $catalog = Ingredient::all();
        $labels = [];
        $ids = [];
        foreach ($catalog as $item) {
            $key = $this->normalize($item->ingredient_name ?: $item->ingredient_name_vi ?: $item->ingredient_key);
            $ids[$item->ingredient_id] = $key;
            foreach ([$item->ingredient_name, $item->ingredient_name_vi, ...($item->aliases ?? [])] as $label) {
                if ($label) $labels[$this->normalize($label)] = $key;
            }
        }
        $this->catalogIndex = [$labels, $ids];
        }
        [$labels, $ids] = $this->catalogIndex;
        $ingredients = $recipe['ingredients_structured'] ?? [];
        $tokens = [];
        if ($ingredients) {
            foreach ($ingredients as $item) {
                $name = $this->normalize($item['name_en'] ?? $item['name_vi'] ?? $item['name'] ?? '');
                $tokens[] = $ids[$item['ingredient_id'] ?? 0] ?? $labels[$name] ?? $name;
            }
        } else {
            foreach (explode(',', (string) ($recipe['ingredients'] ?? '')) as $name) {
                $name = $this->normalize($name);
                if ($name !== '') $tokens[] = $labels[$name] ?? $name;
            }
        }
        $tokens = array_values(array_unique(array_filter($tokens)));
        sort($tokens, SORT_STRING);
        return $tokens;
    }

    private function normalize(string $label): string
    {
        return trim(preg_replace('/\s+/', ' ', Str::ascii(IngredientIdentity::key($label))));
    }
}
