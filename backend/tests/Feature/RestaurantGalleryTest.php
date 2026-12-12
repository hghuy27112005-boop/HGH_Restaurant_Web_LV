<?php

namespace Tests\Feature;

use App\Models\RestaurantPhoto;
use App\Models\RestaurantTable;
use App\Models\TableType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RestaurantGalleryTest extends TestCase
{
    use RefreshDatabase;

    private function table(): RestaurantTable
    {
        $type = TableType::create(['table_type_name' => 'Small', 'capacity' => 5]);
        return RestaurantTable::create(['table_number' => 12, 'table_type_id' => $type->table_type_id, 'floor' => 0, 'zone_code' => 'A', 'map_x' => 0, 'map_y' => 0]);
    }

    private function signIn(string $role = 'admin'): void
    {
        Sanctum::actingAs(User::create(['username' => 'gallery-' . $role, 'email' => $role . '@gallery.test', 'role' => $role]));
    }

    private function photoFields(): array
    {
        return ['caption_vi' => 'Bàn cạnh cửa sổ', 'caption_en' => 'Table by the window', 'is_illustration' => false, 'sort_order' => 0];
    }

    public function test_only_staff_can_change_gallery_content(): void
    {
        $this->table();
        $photo = RestaurantPhoto::create($this->photoFields() + ['path' => 'restaurant-gallery/test.jpg']);
        $this->postJson('/api/admin/restaurant/photos', [])->assertUnauthorized();
        $this->signIn('user');
        $this->postJson('/api/admin/restaurant/photos', [])->assertForbidden();
        $this->putJson('/api/admin/restaurant/tables/12', [])->assertForbidden();
        $this->deleteJson('/api/admin/restaurant/photos/' . $photo->id)->assertForbidden();
        $this->assertDatabaseHas('restaurant_photos', ['id' => $photo->id]);
    }

    public function test_uploaded_table_photo_is_public_and_deleted_with_its_file(): void
    {
        Storage::fake('public');
        $this->table();
        $this->signIn();
        $image = UploadedFile::fake()->createWithContent('table.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a2ioAAAAASUVORK5CYII='));
        $response = $this->post('/api/admin/restaurant/photos', $this->photoFields() + ['table_number' => 12, 'image' => $image], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('table_number', 12)->assertJsonPath('is_illustration', true);
        $photo = RestaurantPhoto::findOrFail($response->json('id'));
        Storage::disk('public')->assertExists($photo->path);
        $this->get('/api/restaurant-gallery/photos/' . $photo->id . '/image')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->getJson('/api/restaurant-gallery')->assertOk()->assertJsonCount(0, 'photos')->assertJsonCount(1, 'tables.0.photos')->assertJsonPath('tables.0.capacity', 5);
        $this->putJson('/api/admin/restaurant/photos/' . $photo->id, array_replace($this->photoFields(), ['sort_order' => 4, 'is_illustration' => true]))->assertOk()->assertJsonPath('is_illustration', true);
        $this->deleteJson('/api/admin/restaurant/photos/' . $photo->id)->assertNoContent();
        Storage::disk('public')->assertMissing($photo->path);
        $this->get('/api/restaurant-gallery/photos/' . $photo->id . '/image')->assertNotFound();
    }

    public function test_edit_can_replace_space_type_and_table_images_without_changing_their_identity(): void
    {
        Storage::fake('public');
        $this->table();
        $this->signIn();
        foreach ([[], ['table_capacity' => 5], ['table_number' => 12]] as $index => $target) {
            $oldPath = "restaurant-gallery/old-{$index}.png";
            Storage::disk('public')->put($oldPath, 'old image');
            $photo = RestaurantPhoto::create($this->photoFields() + $target + ['path' => $oldPath]);
            $oldUrl = $this->getJson('/api/restaurant-gallery')->getContent();
            $image = UploadedFile::fake()->createWithContent('replacement.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a2ioAAAAASUVORK5CYII='));
            $response = $this->post('/api/admin/restaurant/photos/' . $photo->id,
                array_replace($this->photoFields(), ['_method' => 'PUT', 'image' => $image, 'caption_en' => 'New photo', 'is_illustration' => false]), ['Accept' => 'application/json'])
                ->assertOk()->assertJsonPath('id', $photo->id)->assertJsonPath('caption_en', 'New photo')->assertJsonPath('is_illustration', true);
            $photo->refresh();
            $this->assertNotSame($oldPath, $photo->path);
            $this->assertSame($target['table_number'] ?? null, $photo->table_number);
            $this->assertSame($target['table_capacity'] ?? null, $photo->table_capacity);
            Storage::disk('public')->assertMissing($oldPath);
            Storage::disk('public')->assertExists($photo->path);
            $this->get($response->json('url'))->assertOk();
            $this->assertSame($image->get(), Storage::disk('public')->get($photo->path));
            $this->assertStringNotContainsString($response->json('url'), str_replace('\\/', '/', $oldUrl));
        }
        $this->assertDatabaseCount('restaurant_photos', 3);
        $this->assertCount(3, Storage::disk('public')->allFiles());
    }

    public function test_invalid_replacement_keeps_the_original_file_and_details_and_metadata_edits_need_no_image(): void
    {
        Storage::fake('public');
        $this->signIn();
        $path = 'restaurant-gallery/original.png';
        Storage::disk('public')->put($path, 'original image');
        $photo = RestaurantPhoto::create($this->photoFields() + ['path' => $path]);
        $this->post('/api/admin/restaurant/photos/' . $photo->id,
            array_replace($this->photoFields(), ['_method' => 'PUT', 'caption_en' => 'Invalid replacement', 'image' => UploadedFile::fake()->create('fake.jpg', 1, 'text/plain')]), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->assertSame($path, $photo->fresh()->path);
        $this->assertSame($this->photoFields()['caption_en'], $photo->fresh()->caption_en);
        Storage::disk('public')->assertExists($path);
        $fields = $this->photoFields();
        unset($fields['is_illustration']);
        $this->putJson('/api/admin/restaurant/photos/' . $photo->id, $fields)->assertOk()->assertJsonPath('is_illustration', true);
        $this->assertSame($path, $photo->fresh()->path);
        $this->assertTrue($photo->fresh()->is_illustration);
        $this->assertCount(1, Storage::disk('public')->allFiles());
    }

    public function test_authenticated_gallery_separates_general_photos_and_orders_covers(): void
    {
        $this->signIn('user');
        $this->table();
        $base = $this->photoFields() + ['path' => 'restaurant-gallery/example.jpg'];
        RestaurantPhoto::create(array_replace($base, ['sort_order' => 8]));
        $cover = RestaurantPhoto::create(array_replace($base, ['sort_order' => 1]));
        RestaurantPhoto::create($base + ['table_number' => 12]);
        $this->getJson('/api/restaurant-gallery')->assertOk()->assertJsonCount(2, 'photos')->assertJsonPath('photos.0.id', $cover->id)->assertJsonCount(1, 'tables.0.photos');
    }

    public function test_table_descriptions_require_both_languages_and_type_changes_require_an_existing_type(): void
    {
        $this->table();
        $this->signIn();
        $this->putJson('/api/admin/restaurant/tables/12', ['area_vi' => 'Khu A'])->assertUnprocessable()->assertJsonValidationErrors('area_en');
        $this->putJson('/api/admin/restaurant/tables/12', ['area_en' => 'Area A'])->assertUnprocessable()->assertJsonValidationErrors('area_vi');
        $this->putJson('/api/admin/restaurant/tables/12', ['description_vi' => 'Cạnh cửa sổ'])->assertUnprocessable()->assertJsonValidationErrors('description_en');
        $this->putJson('/api/admin/restaurant/tables/12', ['description_en' => 'By the window'])->assertUnprocessable()->assertJsonValidationErrors('description_vi');
        $this->assertNull(RestaurantTable::where('table_number', 12)->value('description_vi'));
        $this->putJson('/api/admin/restaurant/tables/12', ['area_vi' => 'Khu A', 'area_en' => 'Area A', 'description_vi' => 'Cạnh cửa sổ', 'description_en' => 'By the window', 'table_type_id' => 999])
            ->assertUnprocessable()->assertJsonValidationErrors('table_type_id');
        $this->putJson('/api/admin/restaurant/tables/12', ['area_vi' => 'Khu A', 'area_en' => 'Area A',
            'description_vi' => 'Cạnh cửa sổ', 'description_en' => 'By the window'])->assertOk();
        $this->getJson('/api/restaurant-gallery')->assertJsonPath('tables.0.area_en', 'Area A')->assertJsonPath('tables.0.capacity', 5);
    }

    public function test_upload_rejects_non_images_and_missing_english_caption(): void
    {
        Storage::fake('public');
        $this->signIn();
        $this->post('/api/admin/restaurant/photos', array_replace($this->photoFields(), ['image' => UploadedFile::fake()->create('fake.jpg', 1, 'text/plain'), 'caption_en' => '']), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['image', 'caption_en']);
        $this->assertDatabaseCount('restaurant_photos', 0);
        $this->assertCount(0, Storage::disk('public')->allFiles());
    }

    public function test_default_gallery_seeds_the_six_source_images_once_and_exposes_type_fallbacks(): void
    {
        Storage::fake('public');
        $this->signIn('user');
        $this->seed(\Database\Seeders\RestaurantTablesSeeder::class);
        $this->seed(\Database\Seeders\RestaurantGallerySeeder::class);
        $this->seed(\Database\Seeders\RestaurantGallerySeeder::class);
        $this->assertDatabaseCount('restaurant_photos', 6);
        $this->assertCount(2, Storage::disk('public')->allFiles());
        $response = $this->getJson('/api/restaurant-gallery')->assertOk()->assertJsonCount(2, 'photos')
            ->assertJsonPath('photos.0.caption_en', 'HGH Restaurant exterior')->assertJsonPath('photos.0.is_illustration', true)
            ->assertJsonCount(1, 'type_photos.2')->assertJsonCount(1, 'type_photos.5')->assertJsonCount(1, 'type_photos.10')->assertJsonCount(1, 'type_photos.15');
        foreach ($response->json('tables') as $table) {
            $this->assertCount(0, $table['photos']);
            $this->assertCount(1, $table['type_photos']);
            $this->assertSame($table['capacity'], $table['type_photos'][0]['table_capacity']);
        }
        foreach (RestaurantPhoto::all() as $photo) {
            $this->assertNotEmpty($photo->caption_vi);
            $this->assertNotEmpty($photo->caption_en);
            if (str_starts_with($photo->path, 'tables/')) {
                $this->assertFileExists(public_path($photo->path));
            } else {
                Storage::disk('public')->assertExists($photo->path);
            }
            $this->get('/api/restaurant-gallery/photos/' . $photo->id . '/image')->assertOk();
        }
    }

    public function test_gallery_seed_reuses_matching_admin_uploads_and_keeps_other_photos(): void
    {
        Storage::fake('public');
        $ids = [];
        foreach (range(1, 6) as $number) {
            $path = "restaurant-gallery/uploaded-{$number}.png";
            Storage::disk('public')->put($path, file_get_contents(public_path("pics/HGH_Restaurant_pic{$number}.png")));
            $photo = RestaurantPhoto::create($this->photoFields() + ['path' => $path]);
            $ids[$number] = $photo->id;
        }
        $unrelated = RestaurantPhoto::create($this->photoFields() + ['path' => 'restaurant-gallery/custom.png']);
        $this->seed(\Database\Seeders\RestaurantGallerySeeder::class);
        $this->assertDatabaseCount('restaurant_photos', 7);
        $this->assertCount(2, Storage::disk('public')->allFiles());
        foreach ([3 => 2, 4 => 5, 5 => 10, 6 => 15] as $number => $capacity) {
            $this->assertDatabaseHas('restaurant_photos', ['id' => $ids[$number], 'table_capacity' => $capacity]);
        }
        $this->assertDatabaseHas('restaurant_photos', ['id' => $unrelated->id, 'path' => 'restaurant-gallery/custom.png']);
    }

    public function test_type_photos_are_separate_from_general_and_individual_photos(): void
    {
        $this->table();
        $this->signIn();
        Storage::fake('public');
        $image = UploadedFile::fake()->createWithContent('type.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a2ioAAAAASUVORK5CYII='));
        $fields = $this->photoFields();
        unset($fields['is_illustration']);
        $this->post('/api/admin/restaurant/photos', $fields + ['table_capacity' => 5, 'image' => $image], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('is_illustration', true);
        $this->getJson('/api/restaurant-gallery')->assertOk()->assertJsonCount(0, 'photos')
            ->assertJsonCount(1, 'type_photos.5')->assertJsonCount(0, 'tables.0.photos')->assertJsonCount(1, 'tables.0.type_photos');
        $this->post('/api/admin/restaurant/photos', $this->photoFields() + ['table_capacity' => 5, 'table_number' => 12, 'image' => $image], ['Accept' => 'application/json'])->assertUnprocessable();
    }
}
