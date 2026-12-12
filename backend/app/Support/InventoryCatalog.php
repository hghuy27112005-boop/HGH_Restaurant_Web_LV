<?php

namespace App\Support;

final class InventoryCatalog
{
    public const GROUPS = ['protein', 'starch', 'noodles', 'mushroom', 'other'];

    public const UNITS = ['g', 'kg', 'ml', 'l', 'bottle', 'bag', 'carton'];

    public const STANDARD_FACTORS = ['g' => '1', 'kg' => '1000', 'ml' => '1', 'l' => '1000'];

    public static function code(int $id): string
    {
        return 'NL-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    public static function name(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));

        return mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
    }

    public static function text(string $vi, string $en): string
    {
        return PreferredLanguage::fromRequest(request()) === 'en' ? $en : $vi;
    }
}
