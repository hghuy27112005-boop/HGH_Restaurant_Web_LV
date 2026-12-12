<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Daily receipt sequence is a business code, never the lot primary key. */
final class InventoryLotCode
{
    public static function lockDay(): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['inventory-lot:'.now()->format('Ymd')]);
    }

    public static function next(): string
    {
        self::lockDay();
        $prefix = 'LN-'.now()->format('Ymd').'-';
        $max = 0;
        foreach (DB::table('ingredient_stock_lots')->where('batch_code', 'like', $prefix.'%')->pluck('batch_code') as $code) {
            $suffix = substr($code, strlen($prefix));
            if (ctype_digit($suffix)) {
                $max = max($max, (int) $suffix);
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }
}
