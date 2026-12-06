<?php

namespace App\Services;

class TableSeatingPlanner
{
    public function screenAdvice(int $people, array $plan, mixed $screen, bool $english): ?string
    {
        if (!is_array($screen) || ($screen['step'] ?? null) !== 3
            || !in_array($screen['total_tables'] ?? null, [1, 2, 3], true)) return null;
        $parts = [];
        foreach ([
            'large' => ['large', 'large'], 'medium' => ['medium', 'medium'],
            'small' => ['small', 'small'], 'tiny' => ['2 người', 'two-person'],
        ] as $key => $labels) {
            if ($plan[$key]) $parts[] = $english
                ? $plan[$key] . ' ' . $labels[1] . ' ' . ($plan[$key] === 1 ? 'table' : 'tables')
                : $plan[$key] . ' bàn ' . $labels[0];
        }
        $selection = implode(' + ', $parts);
        if ($screen['total_tables'] !== $plan['tables']) {
            $intro = $english
                ? "For {$people} people, choose {$selection}. Your screenshot has {$screen['total_tables']} tables: click Back, change the number of tables to {$plan['tables']}, then Continue. "
                : "{$people} người nên chọn {$selection} nhé. Trong ảnh bạn đang để tổng {$screen['total_tables']} bàn: bấm Quay lại, đổi số bàn thành {$plan['tables']} rồi bấm Tiếp tục. ";
            if ($plan['tiny'] === $plan['tables']) return $intro . ($english
                ? 'The two-person tables will already be selected; click Continue to choose available tables.'
                : 'Trang sẽ chọn sẵn bàn 2 người; bạn bấm Tiếp tục để chọn bàn trống.');
            return $intro . ($english
                ? "The page preselects two-person tables: set them to {$plan['tiny']}, small tables to {$plan['small']}, medium tables to {$plan['medium']} and large tables to {$plan['large']}, then Continue to choose available tables."
                : "Trang tự chọn sẵn bàn 2 người: chỉnh về {$plan['tiny']} bàn 2 người, {$plan['small']} bàn nhỏ, {$plan['medium']} bàn vừa và {$plan['large']} bàn lớn, rồi bấm Tiếp tục để chọn bàn trống.");
        }
        return null;
    }

    /** Minimize table count first, then total seats. Availability is checked at booking time. */
    public function plan(int $people, array $allowedCapacities = [2, 5, 10, 15]): ?array
    {
        if ($people < 1 || $people > 40) return null;
        $best = null;
        for ($large = 0; $large <= 3; $large++) {
            for ($medium = 0; $medium <= 3 - $large; $medium++) {
                for ($small = 0; $small <= 3 - $large - $medium; $small++) {
                    for ($tiny = 0; $tiny <= 3 - $large - $medium - $small; $tiny++) {
                        $counts = [15 => $large, 10 => $medium, 5 => $small, 2 => $tiny];
                        foreach ($counts as $capacity => $count) if ($count && !in_array($capacity, $allowedCapacities, true)) continue 2;
                        $tables = $large + $medium + $small + $tiny;
                        $seats = 15 * $large + 10 * $medium + 5 * $small + 2 * $tiny;
                        if ($tables === 0 || $seats < $people) continue;
                        if ($best === null || $tables < $best['tables'] || ($tables === $best['tables'] && $seats < $best['seats'])) {
                            $best = ['large' => $large, 'medium' => $medium, 'small' => $small, 'tiny' => $tiny,
                                'tables' => $tables, 'seats' => $seats, 'spare' => $seats - $people];
                        }
                    }
                }
            }
        }
        return $best;
    }

    public function advice(int $people, ?array $plan, bool $english): string
    {
        if (!$plan) return $english
            ? "With the selected table sizes, {$people} people cannot fit within the limit of 3 tables per order. Please choose other table sizes or contact the restaurant to arrange seating."
            : "Với các loại bàn đang chọn, {$people} người không đủ chỗ trong giới hạn 3 bàn mỗi đơn. Bạn cần đổi loại bàn hoặc liên hệ nhà hàng để sắp xếp đoàn nhé.";
        $parts = [];
        foreach ([['large', 15, 'lớn'], ['medium', 10, 'vừa'], ['small', 5, 'nhỏ'], ['tiny', 2, '2 người']] as [$key, $capacity, $label]) {
            if ($plan[$key]) $parts[] = $english
                ? $plan[$key] . ' ' . ($capacity === 2 ? 'two-person' : $key) . ' ' . ($plan[$key] === 1 ? 'table' : 'tables') . " ({$capacity} seats each)"
                : $plan[$key] . " bàn {$label} ({$capacity} chỗ/bàn)";
        }
        $selection = implode(' + ', $parts);
        return $english
            ? "For {$people} people, choose {$selection}: {$plan['tables']} tables, {$plan['seats']} seats and {$plan['spare']} spare seats. This uses the fewest tables and then the fewest spare seats; availability depends on your date and time."
            : "Đoàn {$people} người nên chọn {$selection}: tổng {$plan['tables']} bàn, {$plan['seats']} chỗ, dư {$plan['spare']} ghế. Đây là phương án ít bàn nhất rồi ít ghế dư nhất; còn bàn hay không tùy ngày giờ bạn chọn.";
    }
}
