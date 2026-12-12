<?php

namespace App\Support;

final class StockMoneyWords
{
    public static function english(string $amount): string
    {
        [$whole, $fraction] = explode('.', StockDecimal::value($amount, 2));
        $read = function (int $n) use (&$read): string {
            $ones = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
            if ($n < 20) {
                return $ones[$n];
            }
            if ($n < 100) {
                return ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'][intdiv($n, 10)].($n % 10 ? '-'.$ones[$n % 10] : '');
            }
            foreach ([1000000000000000 => 'quadrillion', 1000000000000 => 'trillion', 1000000000 => 'billion', 1000000 => 'million', 1000 => 'thousand', 100 => 'hundred'] as $size => $word) {
                if ($n >= $size) {
                    return $read(intdiv($n, $size)).' '.$word.($n % $size ? ' '.$read($n % $size) : '');
                }
            }

            return '';
        };

        return ucfirst($read((int) $whole)).' Vietnamese dong'.((int) $fraction ? ' and '.$fraction.'/100 dong' : '').'.';
    }

    public static function vietnamese(string $amount): string
    {
        [$whole, $fraction] = explode('.', StockDecimal::value($amount, 2));
        $digits = ['không', 'một', 'hai', 'ba', 'bốn', 'năm', 'sáu', 'bảy', 'tám', 'chín'];
        $groups = [];
        $n = $whole;
        while (strlen($n)) {
            $groups[] = (int) substr($n, -3);
            $n = substr($n, 0, -3);
        }
        $result = [];
        for ($i = count($groups) - 1; $i >= 0; $i--) {
            $v = $groups[$i];
            if (! $v) {
                continue;
            }
            $h = intdiv($v, 100);
            $t = intdiv($v % 100, 10);
            $u = $v % 10;
            $part = [];
            if ($h || $i < count($groups) - 1) {
                $part[] = $digits[$h].' trăm';
            }
            if ($t > 1) {
                $part[] = $digits[$t].' mươi';
            } elseif ($t === 1) {
                $part[] = 'mười';
            } elseif ($u && count($part)) {
                $part[] = 'lẻ';
            }
            if ($u) {
                $part[] = $u === 5 && $t > 0 ? 'lăm' : ($u === 1 && $t > 1 ? 'mốt' : $digits[$u]);
            }
            $suffix = ['', 'nghìn', 'triệu'][$i % 3].str_repeat(' tỷ', intdiv($i, 3));
            $result[] = trim(implode(' ', $part).' '.$suffix);
        }
        $text = (count($result) ? implode(' ', $result) : 'không').' đồng';
        if ((int) $fraction) {
            $text .= ' và '.$fraction.'/100 đồng';
        }

        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1).'.';
    }
}
