<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Decimal arithmetic at inventory boundaries; never round through binary floats. */
final class StockDecimal
{
    public static function value(string|int|float $value, int $scale = 3): string
    {
        return (string) BigDecimal::of((string) $value)->toScale($scale, RoundingMode::HALF_UP);
    }

    public static function add($a, $b, int $scale = 3): string
    {
        return (string) BigDecimal::of((string) $a)->plus((string) $b)->toScale($scale, RoundingMode::HALF_UP);
    }

    public static function sub($a, $b, int $scale = 3): string
    {
        return (string) BigDecimal::of((string) $a)->minus((string) $b)->toScale($scale, RoundingMode::HALF_UP);
    }

    public static function mul($a, $b, int $scale = 3): string
    {
        return (string) BigDecimal::of((string) $a)->multipliedBy((string) $b)->toScale($scale, RoundingMode::HALF_UP);
    }

    public static function div($a, $b, int $scale = 6): string
    {
        return (string) BigDecimal::of((string) $a)->dividedBy((string) $b, $scale, RoundingMode::HALF_UP);
    }

    public static function cmp($a, $b): int
    {
        return BigDecimal::of((string) $a)->compareTo((string) $b);
    }

    public static function abs($a): string
    {
        return (string) BigDecimal::of((string) $a)->abs();
    }

    public static function format($value, int $scale = 3, bool $english = false): string
    {
        $parts = explode('.', self::value($value, $scale));
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', $english ? ',' : '.', $parts[0]);

        return $whole.($scale ? ($english ? '.' : ',').$parts[1] : '');
    }

    public static function min($a, $b): string
    {
        return (string) (self::cmp($a, $b) <= 0 ? $a : $b);
    }

    public static function max($a, $b): string
    {
        return (string) (self::cmp($a, $b) >= 0 ? $a : $b);
    }

    public static function sum(iterable $rows, string $field, int $scale = 3): string
    {
        $total = '0';
        foreach ($rows as $row) {
            $total = self::add($total, is_array($row) ? $row[$field] : $row->$field, $scale);
        }

        return self::value($total, $scale);
    }
}
