<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\User;
use App\Services\ContentModerationService;
use App\Services\GeminiChatbotService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Str;
use Tests\TestCase;

class DishCommunityTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private Dish $dish;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = User::create(['username' => 'Customer', 'email' => 'community@example.test']);
        $type = DB::table('dish_types')->insertGetId(['type_name' => 'Test'], 'type_id');
        $this->dish = Dish::create(['dish_name' => 'Test dish', 'image_url' => '00.jpg', 'type_id' => $type, 'is_active' => true]);
        Sanctum::actingAs($this->customer);
        $this->mock(ContentModerationService::class, function ($mock) {
            $mock->shouldReceive('status')->andReturn(['blocked' => false]);
            $mock->shouldReceive('check')->andReturn(null);
        });
        $this->mock(GeminiChatbotService::class, fn ($mock) => $mock->shouldReceive('generateRatingResponse')->andReturn('Thank you'));
    }

    public function test_customer_can_review_a_completed_purchase_once_per_calendar_month(): void
    {
        Queue::fake();
        $this->travelTo(Carbon::create(2026, 11, 1, 0, 30, 0, 'UTC'));
        $unboughtDish = Dish::create([
            'dish_name' => 'Unbought dish',
            'image_url' => '00.jpg',
            'type_id' => $this->dish->type_id,
            'is_active' => true,
        ]);
        $this->postJson('/api/ratings', ['dish_id' => $unboughtDish->dish_id, 'rating' => 2])
            ->assertForbidden()->assertJsonPath('code', 'dish_not_eligible_for_review');

        $this->createCompletedDeliveryPurchase($this->customer, $this->dish, now()->subHour());
        $url = '/api/ratings';
        $this->getJson('/api/ratings/eligible-dishes')->assertOk()
            ->assertJsonPath('code', 'monthly_dishes_listed')
            ->assertJsonPath('data.0.dish_id', $this->dish->dish_id);
        $this->postJson($url, ['dish_id' => $this->dish->dish_id, 'rating' => 2])->assertOk()
            ->assertJsonPath('code', 'review_created')->assertJsonPath('data.ai_response', 'Thank you');
        $this->assertDatabaseHas('recommendation_exclusions', ['user_id' => $this->customer->user_id, 'dish_id' => $this->dish->dish_id]);
        $this->postJson($url, ['dish_id' => $this->dish->dish_id, 'rating' => 5, 'comment' => 'Delicious'], ['Accept-Language' => 'en'])
            ->assertStatus(409)->assertJsonPath('code', 'review_already_submitted_this_month');
        $this->assertDatabaseCount('reviews', 1);
        $this->assertDatabaseHas('reviews', ['rating' => 2, 'direct_review' => null, 'ai_response' => 'Thank you']);
        $this->assertDatabaseHas('recommendation_exclusions', ['user_id' => $this->customer->user_id, 'dish_id' => $this->dish->dish_id]);
        $this->getJson('/api/ratings/dish/' . $this->dish->dish_id)->assertOk()
            ->assertJsonPath('review_count', 1)->assertJsonPath('my_review.rating', 2)
            ->assertJsonPath('reviews.0.username', 'Customer');

        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        $this->createCompletedDeliveryPurchase($this->customer, $this->dish, now()->subHour());
        $this->postJson($url, ['dish_id' => $this->dish->dish_id, 'rating' => 5])->assertOk();
        $this->assertDatabaseCount('reviews', 2);
        $this->assertDatabaseHas('reviews', ['rating' => 5, 'direct_review' => null]);
        $this->assertDatabaseMissing('recommendation_exclusions', ['user_id' => $this->customer->user_id, 'dish_id' => $this->dish->dish_id]);
        Queue::assertClosurePushed(2);
    }

    public function test_review_is_saved_when_gemini_cannot_generate_a_reply(): void
    {
        Queue::fake();
        $this->createCompletedDeliveryPurchase($this->customer, $this->dish, now()->subHour());
        $this->mock(GeminiChatbotService::class, fn ($mock) => $mock->shouldReceive('generateRatingResponse')->once()->andReturnNull());

        $this->postJson('/api/ratings', ['dish_id' => $this->dish->dish_id, 'rating' => 4])
            ->assertOk()->assertJsonPath('data.ai_response', null);

        $this->assertDatabaseHas('reviews', ['dish_id' => $this->dish->dish_id, 'rating' => 4, 'ai_response' => null]);
    }

    public function test_eligible_dishes_require_completed_delivery_in_the_current_month_and_not_in_the_future(): void
    {
        $this->travelTo(Carbon::create(2026, 11, 1, 0, 30, 0, 'UTC'));
        $validDish = $this->dish;
        $oldDish = $this->createDish('Old purchase');
        $futureDish = $this->createDish('Future completion');
        $incompleteDish = $this->createDish('Incomplete purchase');
        $hiddenDish = $this->createDish('Hidden purchase', false);
        $otherUserDish = $this->createDish('Other user purchase');
        $otherUser = User::create(['username' => 'Other customer', 'email' => 'other-review@example.test']);

        $this->createCompletedDeliveryPurchase($this->customer, $validDish, now()->subMinutes(15));
        $this->createCompletedDeliveryPurchase($this->customer, $oldDish, Carbon::parse('2026-10-31 23:00:00'));
        $this->createCompletedDeliveryPurchase($this->customer, $futureDish, Carbon::parse('2026-11-30 23:00:00'));
        $this->createCompletedDeliveryPurchase($this->customer, $incompleteDish, now()->subHour(), 'shipping');
        $this->createCompletedDeliveryPurchase($this->customer, $hiddenDish, now()->subHour());
        $this->createCompletedDeliveryPurchase($otherUser, $otherUserDish, now()->subHour());

        $response = $this->getJson('/api/ratings/eligible-dishes')->assertOk();
        $this->assertSame([$validDish->dish_id], collect($response->json('data'))->pluck('dish_id')->all());
        $this->assertEqualsCanonicalizing(
            [$oldDish->dish_id, $futureDish->dish_id, $incompleteDish->dish_id, $otherUserDish->dish_id],
            collect($response->json('not_eaten'))->pluck('dish_id')->all()
        );
    }

    public function test_booking_dish_becomes_eligible_after_arrival_time_when_service_starts(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 15)->setTime(10, 30));
        $orderId = 'ORD' . substr(str_replace('-', '', (string) Str::uuid()), 0, 17);
        $bookingId = 'BKG' . substr(str_replace('-', '', (string) Str::uuid()), 0, 17);
        $typeId = DB::table('table_types')->insertGetId([
            'table_type_name' => 'Review test table',
            'capacity' => 2,
        ], 'table_type_id');
        DB::table('restaurant_tables')->insert([
            'table_number' => 9001,
            'table_type_id' => $typeId,
        ]);
        DB::table('orders')->insert([
            'order_id' => $orderId,
            'user_id' => $this->customer->user_id,
            'order_type' => 'booking_table',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
        DB::table('order_items')->insert([
            'order_id' => $orderId,
            'dish_id' => $this->dish->dish_id,
            'quantity' => 1,
        ]);
        DB::table('booking_tables')->insert([
            'booking_id' => $bookingId,
            'order_id' => $orderId,
            'table_number' => 9001,
            'booking_date' => '2026-11-15',
            'start_time' => '10:00:00',
            'end_time' => '11:30:00',
            'B_payment_status' => 'paid',
            'booking_status' => 'Scheduled',
        ]);

        $this->assertSame('Scheduled', DB::table('booking_tables')->where('booking_id', $bookingId)->value('booking_status'));
        $this->travelTo(now()->setTime(10, 1));
        $this->getJson('/api/ratings/eligible-dishes')->assertOk()
            ->assertJsonPath('data.0.dish_id', $this->dish->dish_id);
        $this->assertSame('Scheduled', DB::table('booking_tables')->where('booking_id', $bookingId)->value('booking_status'));
        $this->travelTo(now()->setTime(11, 1));
        $this->getJson('/api/ratings/eligible-dishes')->assertOk()
            ->assertJsonPath('data.0.dish_id', $this->dish->dish_id);
    }

    public function test_inactive_dishes_and_invalid_stars_cannot_be_rated(): void
    {
        $this->postJson('/api/ratings', ['dish_id' => $this->dish->dish_id, 'rating' => 6])->assertUnprocessable();
        $this->dish->update(['is_active' => false]);
        $this->postJson('/api/ratings', ['dish_id' => $this->dish->dish_id, 'rating' => 5])->assertNotFound();
    }

    public function test_customization_and_community_recipe_routes_are_removed(): void
    {
        foreach ([
            ['getJson', '/api/dish-customizations'],
            ['getJson', '/api/dish-customizations/' . $this->dish->dish_id . '/options'],
            ['postJson', '/api/dish-customizations/' . $this->dish->dish_id . '/preview'],
            ['getJson', '/api/community-recipes/' . $this->dish->dish_id],
            ['postJson', '/api/community-recipes/' . $this->dish->dish_id],
        ] as [$method, $uri]) {
            $this->{$method}($uri)->assertNotFound();
        }
    }

    public function test_moderation_blocks_reviews_even_without_comments(): void
    {
        $this->mock(ContentModerationService::class, fn ($mock) => $mock->shouldReceive('status')->andReturn(['blocked' => true]));
        $this->postJson('/api/ratings', ['dish_id' => $this->dish->dish_id, 'rating' => 5])->assertForbidden();
        $this->assertDatabaseCount('reviews', 0);
    }

    private function createCompletedDeliveryPurchase(
        User $user,
        Dish $dish,
        Carbon $completedAt,
        string $status = 'completed'
    ): void {
        $orderId = 'ORD' . substr(str_replace('-', '', (string) Str::uuid()), 0, 17);
        $deliveryId = 'DLV' . substr(str_replace('-', '', (string) Str::uuid()), 0, 17);
        DB::table('orders')->insert([
            'order_id' => $orderId,
            'user_id' => $user->user_id,
            'order_type' => 'delivery',
            'created_at' => $completedAt->copy()->subHour(),
            'updated_at' => $completedAt,
        ]);
        DB::table('order_items')->insert([
            'order_id' => $orderId,
            'dish_id' => $dish->dish_id,
            'quantity' => 1,
        ]);
        DB::table('deliveries')->insert([
            'delivery_id' => $deliveryId,
            'order_id' => $orderId,
            'address' => 'Review test address',
            'delivery_status' => $status,
            'delivered_at' => $status === 'completed' ? $completedAt : null,
        ]);
    }

    private function createDish(string $name, bool $isActive = true): Dish
    {
        return Dish::create([
            'dish_name' => $name,
            'image_url' => '00.jpg',
            'type_id' => $this->dish->type_id,
            'is_active' => $isActive,
        ]);
    }

}
