<?php

namespace App\Services;

class RestaurantLayout
{
    /** Default illustrative layout: 27 tables with 144 seats across four floors. */
    public static function capacities(): array
    {
        return array_fill_keys(range(1, 12), 2) + [
            13 => 5, 14 => 5, 15 => 5, 16 => 5, 17 => 10,
            18 => 5, 19 => 5, 20 => 10, 21 => 10, 22 => 15,
            23 => 5, 24 => 5, 25 => 10, 26 => 10, 27 => 15,
        ];
    }

    public static function defaults(int $number): array
    {
        $floors = [
            0 => ['A' => [1, 2, 3, 4, 5, 6], 'B' => [7, 8, 9, 10, 11, 12]],
            1 => ['A' => [13, 14, 15], 'B' => [16, 17]],
            2 => ['A' => [18, 20, 19], 'B' => [21, 22]],
            3 => ['A' => [23, 25, 24], 'B' => [26, 27]],
        ];

        foreach ($floors as $floor => $zones) {
            foreach ($zones as $zone => $numbers) {
                $position = array_search($number, $numbers, true);
                if ($position !== false) {
                    return [
                        'floor' => $floor,
                        'zone_code' => $zone,
                        'map_x' => $position % 3,
                        // Coordinates are local to each zone; each zone has its own grid.
                        'map_y' => intdiv($position, 3),
                    ];
                }
            }
        }

        return [];
    }

    public static function zoneLayouts(): array
    {
        return [
            ['floor' => 0, 'zone_code' => 'A', 'row_count' => 2, 'column_count' => 3],
            ['floor' => 0, 'zone_code' => 'B', 'row_count' => 2, 'column_count' => 3],
            ['floor' => 1, 'zone_code' => 'A', 'row_count' => 1, 'column_count' => 3],
            ['floor' => 1, 'zone_code' => 'B', 'row_count' => 1, 'column_count' => 3],
            ['floor' => 2, 'zone_code' => 'A', 'row_count' => 1, 'column_count' => 3],
            ['floor' => 2, 'zone_code' => 'B', 'row_count' => 1, 'column_count' => 3],
            ['floor' => 3, 'zone_code' => 'A', 'row_count' => 1, 'column_count' => 3],
            ['floor' => 3, 'zone_code' => 'B', 'row_count' => 1, 'column_count' => 3],
        ];
    }
}
