<?php

namespace App\Services;

class DishRecipeDraftCompleteness
{
    public function fixedQuantityMismatches(array $snapshot, string $language): array
    {
        $names = [];
        foreach ($snapshot['ingredients'] ?? [] as $row) {
            $q = $row['quantities'] ?? [];
            $fixed = ($snapshot['price_profile']['price_group'] ?? null) === 'fixed' || ($row['quantity_category'] ?? null) === 'fixed'
                || (array_key_exists('is_variable',$q) && !$q['is_variable']);
            $values = array_map(fn ($tier) => is_numeric($q[$tier] ?? null) ? (float) $q[$tier] : 0,['low','standard','high']);
            if ($fixed && min($values)>0 && count(array_unique($values))>1) $names[] = $row[$language === 'en' ? 'name_en' : 'name_vi'] ?? '';
        }
        return $names;
    }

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
