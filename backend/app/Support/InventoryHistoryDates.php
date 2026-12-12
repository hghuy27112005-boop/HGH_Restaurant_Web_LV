<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class InventoryHistoryDates
{
    public static function ranges(Request $request): array
    {
        $data = InventoryValidation::validate($request, ['dates' => 'nullable|string|max:4500']);
        if (empty($data['dates'])) {
            return [];
        }
        $dates = array_unique(explode(',', $data['dates']));
        $ranges = [];
        foreach ($dates as $value) {
            try {
                if (count($dates) > 366 || ! preg_match('/^\d{2}\/\d{2}\/\d{4}$/D', $value)) {
                    throw new \InvalidArgumentException;
                }
                $day = Carbon::createFromFormat('!d/m/Y', $value, config('app.timezone'));
                if ($day->format('d/m/Y') !== $value) {
                    throw new \InvalidArgumentException;
                }
                $ranges[] = [$day->format('Y-m-d H:i:s'), $day->copy()->addDay()->format('Y-m-d H:i:s')];
            } catch (\Throwable $error) {
                throw ValidationException::withMessages(['dates' => InventoryCatalog::text('Ngày lọc không hợp lệ. Hãy chọn ngày trên lịch.', 'Invalid filter date. Select dates using the calendar.')]);
            }
        }
        usort($ranges, fn ($a, $b) => strcmp($a[0], $b[0]));
        return $ranges;
    }

    public static function apply($query, Request $request, array $columns): void
    {
        $ranges = self::ranges($request);
        if (!$ranges) return;
        $query->where(function ($group) use ($ranges, $columns) {
            foreach ($ranges as [$start, $end]) {
                foreach ($columns as $column) {
                    $group->orWhere(fn ($part) => $part->where($column, '>=', $start)->where($column, '<', $end));
                }
            }
        });
    }
}
