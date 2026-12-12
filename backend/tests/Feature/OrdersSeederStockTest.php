<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\DishType;
use App\Models\DishRecipeVersion;
use App\Models\Delivery;
use App\Models\Ingredient;
use App\Models\User;
use App\Services\TieredRecipeService;
use Database\Seeders\OrdersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrdersSeederStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_orders_seeder_keeps_canonical_recipe_snapshots_without_fabricating_inventory(): void
    {
        $this->travelTo(now()->setDate(2026, 1, 15)->setTime(12, 0));
        User::create(['username' => 'seed-customer', 'email' => 'seed-customer@example.test']);
        // Replaced tables leave gaps in stable IDs; display numbers start at 1 again.
        $oldType = \App\Models\TableType::create(['table_type_name' => 'Old table', 'capacity' => 4]);
        $oldTable = \App\Models\RestaurantTable::create(['table_number' => 999, 'table_type_id' => $oldType->getKey()]);
        $oldTable->delete();
        $oldType->delete();
        $this->seed(\Database\Seeders\RestaurantTablesSeeder::class);
        $this->assertNotEquals(1, \App\Models\RestaurantTable::where('table_number', 1)->value('restaurant_table_id'));
        $type = DishType::create(['type_name' => 'Fixed price', 'supports_tiered_portions' => false]);
        $dish = Dish::create(['dish_name' => 'Seed soup', 'image_url' => '00.jpg', 'type_id' => $type->type_id, 'price' => 15000]);
        $weighed = Ingredient::create(['ingredient_key' => 'glass noodles', 'ingredient_name' => 'Glass noodles', 'quantity_unit' => 'g']);
        $liquid = Ingredient::create(['ingredient_key' => 'broth', 'ingredient_name' => 'Broth', 'quantity_unit' => 'ml']);
        app(TieredRecipeService::class)->persistFixedPriceDish(
            $dish, [$weighed->ingredient_id, $liquid->ingredient_id], 15000,
            [$weighed->ingredient_id => 30, $liquid->ingredient_id => 250]
        );
        DishRecipeVersion::create([
            'dish_id' => $dish->dish_id, 'version' => 1, 'status' => 'published',
            'snapshot' => ['dish_name' => 'Seed soup', 'ingredients' => [$weighed->ingredient_id, $liquid->ingredient_id]],
            'published_at' => now(),
        ]);

        $this->seed(OrdersSeeder::class);

        $this->assertDatabaseCount('restaurant_tables', 27);
        $this->assertSame(144, (int) DB::table('restaurant_tables as t')->join('table_types as tt', 'tt.table_type_id', '=', 't.table_type_id')->sum('tt.capacity'));
        $bookings = DB::table('booking_tables as b')->join('orders as o', 'o.order_id', '=', 'b.order_id')
            ->join('restaurant_tables as t', 't.table_number', '=', 'b.table_number')
            ->join('table_types as tt', 'tt.table_type_id', '=', 't.table_type_id')
            ->groupBy('o.order_id', 'o.guest_count', 'o.seating_together')
            ->selectRaw("o.order_id, o.guest_count, o.seating_together, COUNT(*) AS tables, SUM(tt.capacity) AS capacity, json_agg(tt.capacity) AS capacities, json_agg(t.table_number) AS table_numbers, COUNT(DISTINCT concat(t.floor, ':', t.zone_code)) AS areas")
            ->get();
        $this->assertNotEmpty($bookings);
        foreach ($bookings as $booking) {
            $this->assertGreaterThanOrEqual(1, $booking->guest_count);
            $this->assertLessThanOrEqual(40, $booking->guest_count);
            $this->assertLessThanOrEqual(3, $booking->tables);
            $this->assertGreaterThanOrEqual($booking->guest_count, (int) $booking->capacity, json_encode($booking, JSON_UNESCAPED_UNICODE));
            $this->assertFalse(\App\Services\SeatingPlanner::hasRedundantTable(
                json_decode($booking->capacities, true, flags: JSON_THROW_ON_ERROR), (int) $booking->guest_count
            ), json_encode($booking, JSON_UNESCAPED_UNICODE));
            if ($booking->seating_together) $this->assertSame(1, (int) $booking->areas);
        }

        $bookingEstimates = DB::table('booking_tables')->whereNotNull('preparation_estimated_at')->limit(50)->get();
        $this->assertNotEmpty($bookingEstimates);
        foreach ($bookingEstimates as $booking) {
            $portions = (int) DB::table('order_items')->where('order_id', $booking->order_id)->sum('quantity');
            $expectedPrep = Delivery::preparationMinutesForPortions($portions);
            $arrival = \Carbon\Carbon::parse($booking->booking_date . ' ' . $booking->start_time);
            $this->assertTrue(\Carbon\Carbon::parse($booking->preparation_estimated_at)->equalTo($arrival->subMinutes($expectedPrep)));
        }

        $deliveryEstimates = DB::table('deliveries')->whereNotNull('preparation_estimated_at')->limit(50)->get();
        $this->assertNotEmpty($deliveryEstimates);
        foreach ($deliveryEstimates as $delivery) {
            $portions = (int) DB::table('order_items')->where('order_id', $delivery->order_id)->sum('quantity');
            $expectedPrep = Delivery::preparationMinutesForPortions($portions);
            $preparedAt = \Carbon\Carbon::parse($delivery->preparation_estimated_at);
            $this->assertTrue(\Carbon\Carbon::parse($delivery->estimated_completion_at)->equalTo(
                $preparedAt->copy()->addMinutes($expectedPrep + (int) $delivery->estimated_duration_minutes)
            ));
        }

        $this->assertDatabaseCount('ingredient_stocks', 0);
        $this->assertDatabaseCount('ingredient_stock_transactions', 0);
        $this->assertDatabaseCount('ingredient_stock_reservations', 0);
        $this->assertSame(0, DB::table('orders')->whereNotNull('stock_deducted_at')->count());

        $snapshotJson = DB::table('order_items')->whereNotNull('ingredient_quantities_snapshot')->value('ingredient_quantities_snapshot');
        $this->assertNotNull($snapshotJson);
        $snapshot = collect(json_decode($snapshotJson, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(30, $snapshot->sole('ingredient_id', $weighed->ingredient_id)['quantity']);
        $this->assertSame('g', $snapshot->sole('ingredient_id', $weighed->ingredient_id)['unit']);
        $this->assertSame(250, $snapshot->sole('ingredient_id', $liquid->ingredient_id)['quantity']);
        $this->assertSame('ml', $snapshot->sole('ingredient_id', $liquid->ingredient_id)['unit']);
    }
}
