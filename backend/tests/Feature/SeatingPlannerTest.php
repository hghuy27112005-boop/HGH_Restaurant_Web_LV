<?php

namespace Tests\Feature;

use App\Models\BookingTable;
use App\Models\Dish;
use App\Models\DishRecipeVersion;
use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\TableType;
use App\Models\User;
use Carbon\Carbon;
use App\Services\GeminiChatbotService;
use App\Services\RestaurantLayout;
use App\Services\SeatingPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SeatingPlannerTest extends TestCase
{
    use RefreshDatabase;

    private function layout(): User
    {
        $this->seed(\Database\Seeders\RestaurantTablesSeeder::class);
        $user = User::create(['username' => 'Seating tester', 'email' => 'seating@example.test', 'tele_number' => '0912345678']);
        Sanctum::actingAs($user);
        return $user;
    }

    private function preferences(array $overrides = []): array
    {
        return array_replace(['guest_count' => 18, 'together' => true, 'floor' => 2, 'floor_mode' => 'required', 'preferred_capacity' => 10, 'priority' => 'fit'], $overrides);
    }

    private function publishRecipe(Dish $dish): void
    {
        DishRecipeVersion::create([
            'dish_id' => $dish->dish_id, 'version' => 1, 'status' => 'published',
            'snapshot' => ['dish_name' => $dish->dish_name], 'published_at' => now(),
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return $this->preferences($overrides) + ['date' => now()->addDays(2)->format('Y-m-d'), 'start_time' => '12:00', 'end_time' => '13:00'];
    }

    private function occupy(User $user, int $number, string $orderId = 'test-booking'): Order
    {
        $order = Order::create(['order_id' => $orderId, 'user_id' => $user->getKey(), 'order_type' => 'booking_table', 'guest_count' => 5, 'seating_together' => true]);
        BookingTable::create(['booking_id' => $orderId, 'order_id' => $orderId, 'table_number' => $number, 'booking_date' => now()->addDays(2)->format('Y-m-d'), 'start_time' => '12:00', 'end_time' => '13:00', 'booking_status' => 'scheduled', 'B_payment_status' => 'paid']);
        return $order;
    }

    public function test_initial_layout_has_twenty_seven_tables_on_four_floors(): void
    {
        $this->layout();
        $this->assertSame([12, 5, 5, 5], collect([0, 1, 2, 3])->map(fn ($floor) => RestaurantTable::where('floor', $floor)->count())->all());
        $this->assertSame(144, RestaurantTable::with('tableType')->get()->sum(fn ($table) => $table->tableType->capacity));
    }

    public function test_admin_can_reposition_tables_but_cannot_overlap_existing_positions(): void
    {
        $user = $this->layout();
        $user->update(['role' => 'admin']);
        $metadata = ['area_vi' => null, 'area_en' => null, 'description_vi' => null, 'description_en' => null,
            'floor' => 0, 'zone_code' => 'A', 'map_x' => 0, 'map_y' => 0];
        $this->putJson('/api/admin/restaurant/tables/2', $metadata)->assertUnprocessable()->assertJsonValidationErrors('map_x');
        $metadata['floor'] = 2;
        $metadata['zone_code'] = 'B';
        $metadata['map_x'] = 2;
        $metadata['map_y'] = 0;
        $this->putJson('/api/admin/restaurant/tables/2', $metadata)->assertOk();
        $this->assertDatabaseHas('restaurant_tables', ['table_number' => 2, 'floor' => 2, 'zone_code' => 'B', 'map_x' => 2, 'map_y' => 0]);
    }

    public function test_suggestions_fit_party_size_and_respect_required_floor_and_area(): void
    {
        $this->layout();
        $response = $this->postJson('/api/booking-tables/seating/suggestions', $this->payload())->assertOk();
        $options = $response->json('suggestions');
        $this->assertNotEmpty($options);
        $this->assertLessThanOrEqual(3, count($options));
        $this->assertSame(25, $options[0]['capacity']);
        foreach ($options as $option) {
            $tables = RestaurantTable::whereIn('table_number', $option['tables'])->get();
            $this->assertGreaterThanOrEqual(18, $option['capacity']);
            $this->assertLessThanOrEqual(3, count($option['tables']));
            $this->assertSame([2], $tables->pluck('floor')->unique()->values()->all());
            $this->assertTrue(app(SeatingPlanner::class)->sameArea($tables));
        }
    }

    public function test_single_fifteen_seat_table_is_valid_for_one_guest(): void
    {
        $this->layout();
        $planner = app(SeatingPlanner::class);
        $context = ['guest_count' => 1, 'together' => true, 'date' => now()->addDays(2)->format('Y-m-d'),
            'start_time' => '12:00', 'end_time' => '13:00', 'floor_mode' => 'prefer', 'floor' => null];
        $planner->assertEfficientSelection([22], $context, 'en');
        $review = $planner->reviewSelection([22], $context + ['preferred_capacity' => 2], []);
        $this->assertTrue($review['allowed']);
        $this->assertSame(15, $review['capacity']);
    }

    public function test_twenty_guests_prefer_fewer_tables_before_preferred_two_seat_type(): void
    {
        $this->layout();
        $options = app(SeatingPlanner::class)->suggest($this->preferences([
            'guest_count' => 20, 'together' => false, 'floor' => null, 'floor_mode' => 'prefer', 'preferred_capacity' => 2,
        ]), []);
        $this->assertNotEmpty($options);
        $this->assertCount(2, $options[0]['tables']);
        $this->assertSame(20, $options[0]['capacity']);
        $capacities = RestaurantTable::whereIn('table_number', $options[0]['tables'])->with('tableType')->get()->map(fn ($table) => $table->tableType->capacity)->sort()->values()->all();
        $this->assertContains($capacities, [[5, 15], [10, 10]]);
    }

    public function test_nineteen_guests_keep_preferred_ten_seat_type_within_minimum_table_count(): void
    {
        $this->layout();
        $options = app(SeatingPlanner::class)->suggest($this->preferences([
            'guest_count' => 19, 'together' => false, 'floor' => null, 'floor_mode' => 'prefer', 'preferred_capacity' => 10,
        ]), []);
        $this->assertNotEmpty($options);
        $this->assertCount(2, $options[0]['tables']);
        $this->assertSame(20, $options[0]['capacity']);
        $this->assertTrue($options[0]['type_match']);
        $this->assertSame([10, 10], RestaurantTable::whereIn('table_number', $options[0]['tables'])->with('tableType')->get()->map(fn ($table) => $table->tableType->capacity)->sort()->values()->all());
    }

    public function test_three_guests_rank_a_five_seat_table_ahead_of_the_preferred_ten_seat_table_on_same_floor(): void
    {
        $this->layout();
        $preferredTen = TableType::where('capacity', 10)->value('table_type_id');
        $options = app(SeatingPlanner::class)->suggest($this->preferences([
            'guest_count' => 3, 'together' => false, 'floor' => 2, 'floor_mode' => 'required', 'preferred_type_id' => $preferredTen,
        ]), []);

        $this->assertNotEmpty($options);
        $this->assertSame(5, $options[0]['capacity']);
        $firstTables = RestaurantTable::whereIn('table_number', $options[0]['tables'])->get();
        $this->assertSame([2], $firstTables->pluck('floor')->unique()->values()->all());
        $this->assertFalse($options[0]['type_match']);
        $this->assertTrue(collect($options)->contains(fn ($option) => $option['type_match'] && $option['capacity'] > 5));
    }

    public function test_required_floor_prevents_a_better_fit_table_on_another_floor_from_being_suggested(): void
    {
        $this->layout();
        $preferredTen = TableType::where('capacity', 10)->value('table_type_id');
        $occupied = [18, 19]; // The two five-seat tables on floor 2.
        $options = app(SeatingPlanner::class)->suggest($this->preferences([
            'guest_count' => 3, 'together' => false, 'floor' => 2, 'floor_mode' => 'required', 'preferred_type_id' => $preferredTen,
        ]), $occupied);

        $this->assertNotEmpty($options);
        $this->assertSame(10, $options[0]['capacity']);
        $this->assertTrue($options[0]['type_match']);
        foreach ($options as $option) {
            $tables = RestaurantTable::whereIn('table_number', $option['tables'])->get();
            $this->assertSame([2], $tables->pluck('floor')->unique()->values()->all());
            $this->assertNotContains(13, $option['tables']);
            $this->assertNotContains(14, $option['tables']);
            $this->assertNotContains(15, $option['tables']);
            $this->assertNotContains(16, $option['tables']);
        }
    }

    public function test_occupied_tables_are_excluded_and_only_owned_orders_can_be_excluded(): void
    {
        $user = $this->layout();
        $order = $this->occupy($user, 8);
        $response = $this->postJson('/api/booking-tables/seating/suggestions', $this->payload())->assertOk()->assertJsonPath('occupied_tables', [8]);
        foreach ($response->json('suggestions') as $option) $this->assertNotContains(8, $option['tables']);
        $this->postJson('/api/booking-tables/seating/suggestions', $this->payload() + ['order_id' => $order->getKey()])->assertOk()->assertJsonPath('occupied_tables', []);
        $other = User::create(['username' => 'Other', 'email' => 'other@seating.test']);
        Sanctum::actingAs($other);
        // Owner-scoped lookup intentionally hides another customer's order as not found.
        $this->postJson('/api/booking-tables/seating/suggestions', $this->payload() + ['order_id' => $order->getKey()])->assertNotFound();
    }

    public function test_terminal_booking_states_are_not_counted_as_occupied_by_suggestions(): void
    {
        $user = $this->layout();
        $order = $this->occupy($user, 8);
        $booking = $order->bookings()->firstOrFail();
        foreach (['completed', 'no_show', 'compensated', 'guest_left', 'rejected', 'cancelled', 'converted_to_delivery'] as $status) {
            $booking->booking_status = $status;
            $booking->save();
            $this->postJson('/api/booking-tables/seating/suggestions', $this->payload())
                ->assertOk()->assertJsonPath('occupied_tables', []);
        }
    }

    public function test_split_seating_requires_explicit_acceptance_and_floor_preferences_are_soft(): void
    {
        $this->layout();
        $planner = app(SeatingPlanner::class);
        $this->assertSame([], $planner->suggest($this->preferences(['guest_count' => 40, 'floor' => null]), []));
        $split = $planner->suggest($this->preferences(['guest_count' => 40, 'floor' => null, 'together' => false]), []);
        $this->assertNotEmpty($split);
        $this->assertFalse($split[0]['nearby']);
        $allGround = RestaurantTable::where('floor', 2)->pluck('table_number')->all();
        $this->assertSame([], $planner->suggest($this->preferences(), $allGround));
        $alternatives = $planner->suggest($this->preferences(['floor_mode' => 'prefer']), $allGround);
        $this->assertNotEmpty($alternatives);
        $this->assertFalse($alternatives[0]['floor_match']);
    }

    public function test_selection_validation_rejects_insufficient_seats_and_different_areas(): void
    {
        $this->layout();
        $planner = app(SeatingPlanner::class);
        foreach ([[[1], 8, true], [[1, 13], 8, true], [[1, 4], 8, true]] as [$numbers, $guests, $together]) {
            try { $planner->assertSelection($numbers, $guests, $together); $this->fail('Invalid seating accepted'); }
            catch (ValidationException $exception) { $this->assertArrayHasKey('tables', $exception->errors()); }
        }
        $this->assertCount(2, $planner->assertSelection([13, 14], 8, false));
        $this->assertCount(2, $planner->assertSelection([18, 19], 8, true));
    }

    public function test_suggestions_reject_invalid_party_size_and_time_without_writing_orders(): void
    {
        $this->layout();
        $this->postJson('/api/booking-tables/seating/suggestions', $this->payload(['guest_count' => 41]))->assertUnprocessable();
        $payload = $this->payload(); $payload['end_time'] = '15:00';
        $this->postJson('/api/booking-tables/seating/suggestions', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_booking_suggestions_use_dynamic_prep_lead_time_from_total_portions(): void
    {
        $this->layout();
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-03 10:00:00', config('app.timezone')));

        $singlePortion = $this->payload(['date' => today()->toDateString(), 'start_time' => '10:29', 'end_time' => '11:29', 'portion_count' => 1]);
        $this->postJson('/api/booking-tables/seating/suggestions', $singlePortion)->assertUnprocessable()->assertJsonValidationErrors('date');
        $singlePortion['start_time'] = '10:30';
        $this->postJson('/api/booking-tables/seating/suggestions', $singlePortion)->assertOk();

        $twentyPortions = $this->payload(['date' => today()->toDateString(), 'start_time' => '13:39', 'end_time' => '14:39', 'portion_count' => 20]);
        $this->postJson('/api/booking-tables/seating/suggestions', $twentyPortions)->assertUnprocessable()->assertJsonValidationErrors('date');
        $twentyPortions['start_time'] = '13:40';
        $this->postJson('/api/booking-tables/seating/suggestions', $twentyPortions)->assertOk();

        $tomorrowOnePortion = $this->payload(['date' => '2026-12-04', 'start_time' => '07:29', 'end_time' => '08:29', 'portion_count' => 1]);
        $this->postJson('/api/booking-tables/seating/suggestions', $tomorrowOnePortion)->assertUnprocessable()->assertJsonValidationErrors('date');
        $tomorrowOnePortion['start_time'] = '07:30';
        $this->postJson('/api/booking-tables/seating/suggestions', $tomorrowOnePortion)->assertOk();

        \Carbon\Carbon::setTestNow();
    }

    public function test_checkout_revalidates_party_size_and_location_before_creating_an_order(): void
    {
        $this->layout();
        $type = DB::table('dish_types')->insertGetId(['type_name' => 'Test menu', 'supports_tiered_portions' => false], 'type_id');
        $dish = Dish::create(['dish_name' => 'Test dish', 'image_url' => '00.jpg', 'type_id' => $type, 'is_active' => true, 'price' => 15000]);
        $ingredient = \App\Models\Ingredient::create(['ingredient_key' => 'seating-revalidation', 'ingredient_name' => 'Test', 'ingredient_name_vi' => 'Thử', 'quantity_unit' => 'g', 'approval_status' => 'approved']);
        app(\App\Services\TieredRecipeService::class)->persistFixedPriceDish($dish, [$ingredient->ingredient_id], 15000, [$ingredient->ingredient_id => 100]);
        $this->publishRecipe($dish);
        $booking = ['tables' => [1], 'guest_count' => 8, 'together' => true, 'start_date' => now()->addDays(2)->format('Y-m-d'), 'start_time' => '12:00', 'end_time' => '13:00'];
        $this->postJson('/api/bills', ['order_type' => 'booking_table', 'items' => [['dish_id' => $dish->getKey(), 'quantity' => 1]], 'booking_table' => $booking])->assertUnprocessable();
        $booking['tables'] = [1, 13];
        $this->postJson('/api/bills', ['order_type' => 'booking_table', 'items' => [['dish_id' => $dish->getKey(), 'quantity' => 1]], 'booking_table' => $booking])->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        $booking['tables'] = [18, 19];
        $booking['required_floor'] = 1;
        $this->postJson('/api/bills', ['order_type' => 'booking_table', 'items' => [['dish_id' => $dish->getKey(), 'quantity' => 1]], 'booking_table' => $booking])->assertUnprocessable();
        $booking['required_floor'] = 2;
        $created = $this->postJson('/api/bills', ['order_type' => 'booking_table', 'items' => [['dish_id' => $dish->getKey(), 'quantity' => 1]], 'booking_table' => $booking])->assertCreated();
        $this->assertDatabaseHas('orders', ['order_id' => $created->json('data.order_id'), 'guest_count' => 8, 'seating_together' => true]);
        $this->assertDatabaseCount('booking_tables', 2);
        $this->postJson('/api/bills', ['order_type' => 'booking_table', 'items' => [['dish_id' => $dish->getKey(), 'quantity' => 1]], 'booking_table' => $booking])->assertUnprocessable();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_booking_checkout_enforces_dynamic_prep_lead_before_creating_order(): void
    {
        $this->layout();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', config('app.timezone')));
        $type = DB::table('dish_types')->insertGetId(['type_name' => 'Lead-time test', 'supports_tiered_portions' => false], 'type_id');
        $dish = Dish::create(['dish_name' => 'Lead-time dish', 'image_url' => '00.jpg', 'type_id' => $type, 'is_active' => true, 'price' => 15000]);
        $ingredient = \App\Models\Ingredient::create(['ingredient_key' => 'lead-time-test', 'ingredient_name' => 'Test', 'ingredient_name_vi' => 'Thử', 'quantity_unit' => 'g', 'approval_status' => 'approved']);
        app(\App\Services\TieredRecipeService::class)->persistFixedPriceDish($dish, [$ingredient->ingredient_id], 15000, [$ingredient->ingredient_id => 100]);
        $this->publishRecipe($dish);
        $booking = ['tables' => [18, 19], 'guest_count' => 8, 'together' => true, 'required_floor' => 2,
            'start_date' => today()->toDateString(), 'start_time' => '10:49', 'end_time' => '11:49'];
        $payload = ['order_type' => 'booking_table', 'items' => [['dish_id' => $dish->getKey(), 'quantity' => 3]], 'booking_table' => $booking];

        $this->postJson('/api/bills', $payload)->assertUnprocessable()
            ->assertJsonPath('code', 'booking_preparation_time_too_early')
            ->assertJsonPath('preparation_minutes', 50);
        $this->assertDatabaseCount('orders', 0);

        $payload['booking_table']['start_time'] = '10:50';
        $payload['booking_table']['end_time'] = '11:50';
        $this->postJson('/api/bills', $payload)->assertCreated();
        $this->assertDatabaseCount('orders', 1);

        $payload['booking_table']['start_date'] = '2026-12-04';
        $payload['booking_table']['start_time'] = '07:49';
        $payload['booking_table']['end_time'] = '08:49';
        $this->postJson('/api/bills', $payload)->assertUnprocessable()
            ->assertJsonPath('code', 'booking_preparation_time_too_early')
            ->assertJsonPath('preparation_minutes', 50);
        $payload['booking_table']['start_time'] = '07:50';
        $payload['booking_table']['end_time'] = '08:50';
        $this->postJson('/api/bills', $payload)->assertCreated();
        $this->assertDatabaseCount('orders', 2);
        Carbon::setTestNow();
    }

    public function test_redundant_tables_are_rejected_but_necessary_extra_seats_are_allowed(): void
    {
        $this->layout();
        $planner = app(SeatingPlanner::class);
        foreach ([[20, 21, 25], [20, 21, 26]] as $numbers) {
            try { $planner->assertSelection($numbers, 20, false, 'en'); $this->fail('Redundant tables accepted'); }
            catch (ValidationException $exception) { $this->assertStringContainsString('unnecessary tables', $exception->errors()['tables'][0]); }
        }
        $this->assertCount(2, $planner->assertSelection([21, 22], 20, true));
        $this->assertCount(3, $planner->assertSelection([20, 21, 22], 26, false));
        $this->assertCount(1, $planner->assertSelection([22], 6, true));
        foreach ([1, 20, 21] as $guests) {
            $options = $planner->suggest($this->preferences(['guest_count' => $guests, 'together' => false, 'floor' => null]), []);
            $this->assertNotEmpty($options);
            foreach ($options as $option) {
                $tables = $planner->assertSelection($option['tables'], $guests, false);
                $this->assertLessThan($guests, $option['capacity'] - $tables->min(fn ($table) => $table->tableType->capacity));
            }
        }
    }

    public function test_checkout_requires_guest_count_and_blocks_redundant_tables_without_creating_orders(): void
    {
        $this->layout();
        $type = DB::table('dish_types')->insertGetId(['type_name' => 'Test menu', 'supports_tiered_portions' => false], 'type_id');
        $dish = Dish::create(['dish_name' => 'Test dish', 'image_url' => '00.jpg', 'type_id' => $type, 'is_active' => true, 'price' => 15000]);
        $ingredient = \App\Models\Ingredient::create(['ingredient_key' => 'seating-redundancy', 'ingredient_name' => 'Test', 'ingredient_name_vi' => 'Thử', 'quantity_unit' => 'g', 'approval_status' => 'approved']);
        app(\App\Services\TieredRecipeService::class)->persistFixedPriceDish($dish, [$ingredient->ingredient_id], 15000, [$ingredient->ingredient_id => 100]);
        $this->publishRecipe($dish);
        $payload = ['order_type' => 'booking_table', 'items' => [['dish_id' => $dish->getKey(), 'quantity' => 1]],
            'booking_table' => ['tables' => [20, 21, 25], 'guest_count' => 20, 'together' => false,
                'start_date' => now()->addDays(2)->format('Y-m-d'), 'start_time' => '12:00', 'end_time' => '13:00']];
        $this->postJson('/api/bills', $payload, ['Accept-Language' => 'en'])->assertUnprocessable()->assertJsonPath('message', 'You have selected unnecessary tables. Removing at least one table still leaves enough seats for your group. Reduce the table count to continue.');
        $this->assertDatabaseCount('orders', 0);
        unset($payload['booking_table']['guest_count']);
        $this->postJson('/api/bills', $payload)->assertUnprocessable()->assertJsonValidationErrors('booking_table.guest_count');
        $payload['booking_table']['guest_count'] = 20;
        $payload['booking_table']['tables'] = [20, 22];
        $payload['booking_table']['together'] = true;
        $this->postJson('/api/bills', $payload, ['Accept-Language' => 'en'])->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        $payload['booking_table']['tables'] = [21, 22];
        $this->postJson('/api/bills', $payload)->assertCreated();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_checkout_allocates_unique_invoices_when_legacy_booking_codes_overlap(): void
    {
        $user = $this->layout();
        $legacy = $this->occupy($user, 1, 'legacy-booking');
        $prefix = now()->addDays(2)->format('dmy') . '1';
        \App\Models\Bill::create(['bill_id' => $prefix . '001', 'order_id' => $legacy->getKey(),
            'user_id' => $user->getKey(), 'total_price' => 15000, 'payment_method' => 'unpaid', 'created_at' => now()]);
        $type = DB::table('dish_types')->insertGetId(['type_name' => 'Test menu', 'supports_tiered_portions' => false], 'type_id');
        $dish = Dish::create(['dish_name' => 'Test dish', 'image_url' => '00.jpg', 'type_id' => $type, 'is_active' => true, 'price' => 15000]);
        $ingredient = \App\Models\Ingredient::create(['ingredient_key' => 'seating-invoice', 'ingredient_name' => 'Test', 'ingredient_name_vi' => 'Thử', 'quantity_unit' => 'g', 'approval_status' => 'approved']);
        app(\App\Services\TieredRecipeService::class)->persistFixedPriceDish($dish, [$ingredient->ingredient_id], 15000, [$ingredient->ingredient_id => 100]);
        $this->publishRecipe($dish);
        foreach ([[18, 19, 20], [23, 24, 25]] as $index => $tables) {
            $payload = ['order_type' => 'booking_table', 'items' => [['dish_id' => $dish->getKey(), 'quantity' => 1]],
                'booking_table' => ['tables' => $tables, 'guest_count' => 20, 'together' => true,
                    'start_date' => now()->addDays(2)->format('Y-m-d'), 'start_time' => '12:00', 'end_time' => '13:00']];
            $this->postJson('/api/bills', $payload)->assertCreated()->assertJsonPath('data.bill_id', $prefix . sprintf('%03d', $index + 2));
        }
        $this->assertDatabaseHas('bills', ['bill_id' => $prefix . '001', 'order_id' => $legacy->getKey()]);
        $this->assertDatabaseCount('bills', 3);
        $this->assertDatabaseCount('orders', 3);
        $this->assertDatabaseCount('booking_tables', 7);
    }

    public function test_existing_order_cannot_bypass_redundant_seating_at_payment_or_modification(): void
    {
        $user = $this->layout();
        $order = $this->occupy($user, 20, 'old-redundant');
        $order->update(['guest_count' => 20, 'seating_together' => false]);
        foreach ([21, 25] as $number) BookingTable::create(['booking_id' => 'old-redundant-' . $number,
            'order_id' => $order->getKey(), 'table_number' => $number, 'booking_date' => now()->addDays(2)->format('Y-m-d'),
            'start_time' => '12:00', 'end_time' => '13:00', 'booking_status' => 'scheduled', 'B_payment_status' => 'unpaid']);
        BookingTable::where('order_id', $order->getKey())->update(['booking_status' => 'Scheduled', 'B_payment_status' => 'paid']);
        $this->postJson('/api/vnpay/create-payment-url', ['order_id' => $order->getKey()])
            ->assertUnprocessable()->assertJsonValidationErrors('tables');
        $this->postJson('/api/booking-tables/modify', ['order_id' => $order->getKey(), 'tables' => [20, 21, 25],
            'start_date' => now()->addDays(2)->format('Y-m-d'), 'start_time' => '12:00', 'end_time' => '13:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('tables');
        $this->assertDatabaseHas('orders', ['order_id' => $order->getKey(), 'guest_count' => 20]);
        $this->assertDatabaseCount('bills', 0);
    }

    public function test_review_allows_valid_manual_choice_and_returns_more_efficient_alternatives(): void
    {
        $this->layout();
        $planner = app(SeatingPlanner::class);
        $preferences = $this->preferences(['guest_count' => 20, 'together' => false, 'floor' => null, 'preferred_capacity' => 15]);
        $review = $planner->reviewSelection([20, 22], $preferences, []);
        $this->assertTrue($review['allowed']);
        $this->assertNull($review['reason']);
        $this->assertSame(20, $review['alternatives'][0]['capacity']);
        foreach ($planner->suggest($preferences, []) as $option) {
            $this->assertGreaterThanOrEqual(20, $option['capacity']);
            $this->assertLessThanOrEqual(3, count($option['tables']));
        }
        $occupied = RestaurantTable::whereNotIn('table_number', [20, 22])->pluck('table_number')->all();
        $this->assertTrue($planner->reviewSelection([20, 22], $preferences, $occupied)['allowed']);
    }

    public function test_capacity_review_preserves_the_selected_floor_proximity_and_table_count(): void
    {
        $this->layout();
        $planner = app(SeatingPlanner::class);
        $preferences = $this->preferences(['guest_count' => 20, 'together' => true, 'floor' => 2]);
        $review = $planner->reviewSelection([21, 22], $preferences, []);
        $this->assertTrue($review['allowed']);
        $this->assertSame(25, $review['capacity']);
    }

    public function test_gemini_reviews_live_manual_selection_and_cache_changes_with_availability(): void
    {
        $user = $this->layout();
        config(['services.gemini.api_key_admin' => 'test-key', 'services.gemini.api_key_user' => 'test-key']);
        Http::fakeSequence()->push(['candidates' => [['content' => ['parts' => [['text' => '{"verdict":"suitable","recommended_option_id":null}']]]]]])
            ->push(['candidates' => [['content' => ['parts' => [['text' => '{"verdict":"suitable","recommended_option_id":null}']]]]]]);
        $payload = $this->payload(['guest_count' => 20, 'together' => false, 'floor' => null, 'preferred_capacity' => 15]) + ['tables' => [22, 27]];
        $this->postJson('/api/booking-tables/seating/review', $payload)->assertOk()->assertJsonPath('allowed', true)
            ->assertJsonPath('reason', null)->assertJsonPath('ai_reviewed', true)->assertJsonPath('alternatives.0.capacity', 20);
        $this->postJson('/api/booking-tables/seating/review', $payload)->assertOk();
        Http::assertSentCount(1);
        $prompt = Http::recorded()[0][0]['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('"selected_tables":[22,27]', $prompt);
        $this->assertStringContainsString('"available":true', $prompt);
        $this->assertStringNotContainsString($user->email, $prompt);
        foreach (RestaurantTable::with('tableType')->get()->filter(fn ($table) => $table->tableType->capacity < 15) as $table) {
            $this->occupy($user, $table->table_number, 'busy-' . $table->table_number);
        }
        $this->postJson('/api/booking-tables/seating/review', $payload)->assertOk()->assertJsonPath('allowed', true)->assertJsonPath('ai_reviewed', true);
        Http::assertSentCount(2);
    }

    public function test_gemini_cannot_approve_oversized_seating_or_invent_an_option(): void
    {
        $this->layout();
        config(['services.gemini.api_key_admin' => 'test-key', 'services.gemini.api_key_user' => 'test-key']);
        Http::fakeSequence()->push(['candidates' => [['content' => ['parts' => [['text' => '{"verdict":"suitable","recommended_option_id":null}']]]]]])
            ->push(['candidates' => [['content' => ['parts' => [['text' => '{"verdict":"change_tables","recommended_option_id":999}']]]]]]);
        $payload = $this->payload(['guest_count' => 20, 'together' => false, 'floor' => null]) + ['tables' => [20, 21, 25]];
        foreach ([1, 2] as $attempt) $this->postJson('/api/booking-tables/seating/review', $payload)->assertOk()
            ->assertJsonPath('allowed', false)->assertJsonPath('reason', 'redundant')->assertJsonPath('ai_reviewed', false);
    }

    public function test_payment_revalidates_table_activity_after_booking_was_created(): void
    {
        $user = $this->layout();
        $order = $this->occupy($user, 21, 'oversized-pending');
        $order->update(['guest_count' => 20, 'seating_together' => false]);
        BookingTable::create(['booking_id' => 'oversized-second', 'order_id' => $order->getKey(), 'table_number' => 22,
            'booking_date' => now()->addDays(2)->format('Y-m-d'), 'start_time' => '12:00', 'end_time' => '13:00',
            'booking_status' => 'scheduled', 'B_payment_status' => 'unpaid']);
        BookingTable::where('order_id', $order->getKey())->update(['booking_status' => 'Scheduled', 'B_payment_status' => 'paid']);
        RestaurantTable::where('table_number', 21)->update(['is_active' => false]);
        $this->postJson('/api/vnpay/create-payment-url', ['order_id' => $order->getKey()])->assertUnprocessable()->assertJsonValidationErrors('tables');
        $this->postJson('/api/booking-tables/modify', ['order_id' => $order->getKey(), 'tables' => [21, 22],
            'start_date' => now()->addDays(2)->format('Y-m-d'), 'start_time' => '12:00', 'end_time' => '13:00'])->assertUnprocessable();
        $this->assertDatabaseCount('bills', 0);
    }
}
