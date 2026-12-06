<?php

namespace Database\Seeders;

use App\Models\RestaurantTable;
use App\Models\TableType;
use App\Services\RestaurantLayout;
use App\Models\RestaurantTableZone;
use Illuminate\Database\Seeder;

class RestaurantTablesSeeder extends Seeder
{
    public function run(): void
    {
        $types = [];
        $defaultTypes = TableType::where('is_default', true)->orderBy('table_type_id')->get()->values();
        foreach ([2, 5, 10, 15] as $index => $capacity) {
            $type = TableType::where('is_default', true)->where('capacity', $capacity)->first()
                ?? TableType::where('capacity', $capacity)->where('table_type_name', "Bàn {$capacity} người")->first()
                ?? $defaultTypes->get($index);
            if (!$type) $type = new TableType();
            $type->fill(['table_type_name' => "Bàn {$capacity} người", 'table_type_name_en' => "{$capacity}-person table", 'capacity' => $capacity, 'is_default' => true])->save();
            $types[$capacity] = $type->getKey();
        }
        foreach (RestaurantLayout::capacities() as $number => $capacity) {
            $table = RestaurantTable::where('table_number', $number)->where('is_active', true)->first() ?? new RestaurantTable();
            $table->fill(['table_number' => $number, 'is_active' => true, 'table_type_id' => $types[$capacity]] + RestaurantLayout::defaults($number))->save();
        }
        foreach (RestaurantLayout::zoneLayouts() as $zone) RestaurantTableZone::firstOrCreate(
            ['floor' => $zone['floor'], 'zone_code' => $zone['zone_code']],
            ['row_count' => $zone['row_count'], 'column_count' => $zone['column_count']]
        );

        // The table inventory and its default image catalog are seeded together.
        $this->call(RestaurantGallerySeeder::class);
    }
}
