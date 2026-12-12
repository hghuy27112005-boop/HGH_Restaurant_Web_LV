<?php

namespace Tests\Feature;

use App\Models\IngredientStock;
use App\Models\StockDocument;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class DemoDatabaseSeedTest extends TestCase
{
    use DatabaseMigrations;

    public function test_fresh_demo_seed_runs_with_new_inventory_schema_in_isolated_public_directory(): void
    {
        Mail::fake();
        Http::preventStrayRequests();
        $sourcePublic = public_path();
        // Seeders synchronize/delete public media. Never point a test at the live public tree.
        $sandbox = storage_path('framework/testing/seed-'.Str::uuid());
        File::ensureDirectoryExists($sandbox);
        foreach (['pics', 'dish_proposals_seed'] as $directory) {
            File::copyDirectory($sourcePublic.DIRECTORY_SEPARATOR.$directory, $sandbox.DIRECTORY_SEPARATOR.$directory);
        }
        $this->app->usePublicPath($sandbox);
        try {
            $this->seed(DatabaseSeeder::class);
            $this->assertDatabaseHas('users', ['username' => 'admin', 'role' => 'admin']);
            $this->assertDatabaseHas('users', ['username' => 'DemoKitchen', 'role' => 'kitchen']);
            $this->assertGreaterThan(0, StockDocument::where('kind', 'receipt')->where('status', 'confirmed')->count());
            $this->assertGreaterThan(0, IngredientStock::count());
            $this->assertDatabaseCount('restaurant_tables', 27);
        } finally {
            $this->app->usePublicPath($sourcePublic);
            $resolved = realpath($sandbox);
            $testRoot = realpath(storage_path('framework/testing'));
            if ($resolved && $testRoot && str_starts_with($resolved, $testRoot.DIRECTORY_SEPARATOR)) {
                File::deleteDirectory($resolved);
            }
        }
    }
}
