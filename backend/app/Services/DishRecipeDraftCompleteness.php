<?php

namespace App\Services;

class DishRecipeDraftCompleteness
{
    public function isComplete(array $snapshot): bool
    {
        $language = $snapshot['language'] ?? 'vi';
        $recipe = $snapshot[$language === 'en' ? 'instructions_en' : 'instructions'] ?? '';
        $rows = $snapshot['ingredients'] ?? [];
        if (!trim((string) $recipe) || !is_array($rows) || !$rows) return false;
        foreach ($rows as $row) {
            if (empty($row['ingredient_id']) && !trim((string) ($row['name_vi'] ?? '')) && !trim((string) ($row['name_en'] ?? ''))) return false;
            $q = $row['quantities'] ?? [];
            if (!in_array($q['unit'] ?? null, ['g', 'ml'], true)) return false;
            foreach (['low', 'standard', 'high'] as $tier) {
                if (!is_numeric($q[$tier] ?? null) || !is_finite((float) $q[$tier]) || (float) $q[$tier] <= 0 || (float) $q[$tier] > 99999999.99) return false;
            }
            if ((float) $q['low'] > (float) $q['standard'] || (float) $q['standard'] > (float) $q['high']) return false;
            $fixed = ($snapshot['price_profile']['price_group'] ?? null) === 'fixed' || ($row['quantity_category'] ?? null) === 'fixed'
                || (array_key_exists('is_variable', $q) && !$q['is_variable']);
            if ($fixed && ((float) $q['low'] !== (float) $q['standard'] || (float) $q['standard'] !== (float) $q['high'])) return false;
        }
        return true;
    }
}
