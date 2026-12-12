<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\RestaurantTable;
use App\Models\TableType;
use App\Models\User;
use App\Services\RestaurantLayout;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConcurrentSeatingCheckoutTest extends TestCase
{
    // Committed fixtures must be visible to both independent worker connections.
    use DatabaseMigrations;

    public function test_two_simultaneous_checkouts_for_the_same_table_create_only_one_complete_order(): void
    {
        $this->assertSame('hgh_restaurant_test', DB::selectOne('SELECT current_database() AS name')->name);
        $type = TableType::create(['table_type_name' => 'Test booth', 'capacity' => 5]);
        RestaurantTable::create(['table_number' => 1, 'table_type_id' => $type->getKey()] + RestaurantLayout::defaults(1));
        $dishType = DB::table('dish_types')->insertGetId(['type_name' => 'Test menu', 'supports_tiered_portions' => false], 'type_id');
        $dish = Dish::create(['dish_name' => 'Race test dish', 'image_url' => '00.jpg', 'type_id' => $dishType, 'is_active' => true, 'price' => 15000]);
        $ingredient = \App\Models\Ingredient::create(['ingredient_key' => 'concurrent-seating-test', 'ingredient_name' => 'Test', 'ingredient_name_vi' => 'Thử', 'quantity_unit' => 'g', 'approval_status' => 'approved']);
        app(\App\Services\TieredRecipeService::class)->persistFixedPriceDish($dish, [$ingredient->ingredient_id], 15000, [$ingredient->ingredient_id => 100]);
        \App\Models\DishRecipeVersion::create(['dish_id' => $dish->dish_id, 'version' => 1, 'status' => 'published',
            'snapshot' => ['dish_name' => $dish->dish_name], 'published_at' => now()]);
        app(\App\Services\InventoryLedgerService::class)->receivePurchase($ingredient->ingredient_id, 1000, 'g', 10000, null,
            expiryDate: now()->addDays(10)->toDateString(), standardUnit: true);
        $payload = ['order_type' => 'booking_table', 'items' => [['dish_id' => $dish->getKey(), 'quantity' => 1]],
            'booking_table' => ['tables' => [1], 'guest_count' => 1, 'together' => true,
                'start_date' => now()->addDays(2)->format('Y-m-d'), 'start_time' => '12:00', 'end_time' => '13:00']];
        $workers = [];
        $name = 'seating-race-' . bin2hex(random_bytes(5));
        DB::select('SELECT pg_advisory_lock(6142026)');
        try {
            for ($i = 0; $i < 2; $i++) {
                $user = User::create(['username' => 'Race tester ' . $i, 'email' => "race{$i}@example.test", 'tele_number' => '091234567' . $i]);
                $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', base_path('tests/Fixtures/seating_checkout_worker.php')],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
                $this->assertIsResource($process);
                fwrite($pipes[0], json_encode(['connection' => config('database.connections.pgsql'), 'name' => $name . '-' . $i,
                    'user_id' => $user->getKey(), 'payload' => $payload]));
                fclose($pipes[0]);
                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);
                $workers[] = ['process' => $process, 'pipes' => $pipes];
            }
            $deadline = microtime(true) + 25;
            do {
                $waiting = (int) DB::selectOne("SELECT count(*) AS n FROM pg_stat_activity WHERE application_name LIKE ? AND wait_event_type = 'Lock' AND query LIKE '%6142026%'", [$name . '%'])->n;
                if ($waiting === 2) break;
                usleep(100000);
            } while (microtime(true) < $deadline);
            $this->assertSame(2, $waiting, 'Both checkout processes must be waiting concurrently at the transaction lock.');
            DB::select('SELECT pg_advisory_unlock(6142026)');
            $results = [];
            foreach ($workers as $worker) {
                $deadline = microtime(true) + 25;
                while (proc_get_status($worker['process'])['running'] && microtime(true) < $deadline) usleep(100000);
                $output = stream_get_contents($worker['pipes'][1]);
                $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            }
            $statuses = array_column($results, 'status');
            sort($statuses);
            $this->assertSame([201, 422], $statuses, json_encode($results, JSON_UNESCAPED_UNICODE));
            $this->assertDatabaseCount('orders', 1);
            $this->assertDatabaseCount('bills', 1);
            $this->assertDatabaseCount('booking_tables', 1);
            $this->assertDatabaseCount('order_items', 1);
        } finally {
            DB::select('SELECT pg_advisory_unlock(6142026)');
            foreach ($workers as $worker) {
                if (proc_get_status($worker['process'])['running']) proc_terminate($worker['process']);
                fclose($worker['pipes'][1]);
                fclose($worker['pipes'][2]);
                proc_close($worker['process']);
            }
        }
    }
}
