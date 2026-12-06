<?php

namespace Tests\Feature;

use App\Models\RestaurantTable;
use App\Models\RestaurantTableZone;
use App\Models\SaleOffEvent;
use App\Models\TableType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerUpdatesAccessTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(): void
    {
        Sanctum::actingAs(User::create([
            'username' => 'updates-viewer',
            'email' => 'updates@example.test',
            'role' => 'user',
        ]));
    }

    private function seedUpdateContent(): void
    {
        $type = TableType::create(['table_type_name' => 'Small table', 'capacity' => 2]);
        RestaurantTable::create([
            'table_number' => 1, 'table_type_id' => $type->table_type_id,
            'floor' => 0, 'zone_code' => 'A', 'map_x' => 0, 'map_y' => 0,
        ]);
        RestaurantTableZone::create(['floor' => 0, 'zone_code' => 'A', 'row_count' => 1, 'column_count' => 3]);
        SaleOffEvent::create([
            'name' => 'December event', 'sale_off_percentage' => 20,
            'start_time' => now()->addHour(), 'end_time' => now()->addHours(2),
        ]);
    }

    public function test_updates_data_apis_reject_guests_but_keep_space_photos_public(): void
    {
        $this->getJson('/api/restaurant-gallery')->assertUnauthorized();
        $this->postJson('/api/booking-tables/availability', [
            'date' => now()->addDay()->format('Y-m-d'), 'start_time' => '18:00:00', 'end_time' => '19:00:00',
        ])->assertUnauthorized();
        $this->getJson('/api/sale-off-events')->assertUnauthorized();
        $this->getJson('/api/sale-off-events/1')->assertUnauthorized();

        $this->getJson('/api/restaurant-gallery/space')->assertOk()
            ->assertJsonStructure(['photos'])
            ->assertJsonMissingPath('tables');
    }

    public function test_authenticated_customer_can_read_update_data_without_public_caching(): void
    {
        $this->seedUpdateContent();
        $this->signIn();

        $gallery = $this->getJson('/api/restaurant-gallery')->assertOk()
            ->assertJsonPath('tables.0.table_number', 1);
        $this->assertPrivateNoStore($gallery->headers->get('Cache-Control'));
        $availability = $this->postJson('/api/booking-tables/availability', [
            'date' => now()->addDay()->format('Y-m-d'), 'start_time' => '18:00:00', 'end_time' => '19:00:00',
        ])->assertOk()->assertJsonPath('occupied_tables', []);
        $this->assertPrivateNoStore($availability->headers->get('Cache-Control'));
        $events = $this->getJson('/api/sale-off-events')->assertOk()->assertJsonPath('data.0.name', 'December event');
        $this->assertPrivateNoStore($events->headers->get('Cache-Control'));
        $event = $this->getJson('/api/sale-off-events/1')->assertOk();
        $this->assertPrivateNoStore($event->headers->get('Cache-Control'));
    }

    private function assertPrivateNoStore(?string $header): void
    {
        $header = strtolower((string) $header);
        $this->assertStringContainsString('private', $header);
        $this->assertStringContainsString('no-store', $header);
    }
}
