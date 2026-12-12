<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Seeders may replace public images; keep test writes away from demo media. */
    public function seed($class = 'Database\\Seeders\\DatabaseSeeder')
    {
        $imageSeeders = [\Database\Seeders\RestaurantTablesSeeder::class, \Database\Seeders\RestaurantGallerySeeder::class];
        if (array_intersect((array) $class, $imageSeeders) && public_path() === base_path('public')) {
            $original = public_path();
            $sandbox = storage_path('framework/testing/gallery-'.\Illuminate\Support\Str::uuid());
            \Illuminate\Support\Facades\File::ensureDirectoryExists($sandbox.'/pics');
            foreach (range(1, 6) as $number) {
                copy($original."/pics/HGH_Restaurant_pic{$number}.png", $sandbox."/pics/HGH_Restaurant_pic{$number}.png");
            }
            $this->app->usePublicPath($sandbox);
            $diskRoot = str_replace('\\', '/', \Illuminate\Support\Facades\Storage::disk('public')->path(''));
            if (!str_contains($diskRoot, '/framework/testing/')) {
                \Illuminate\Support\Facades\Storage::fake('public');
            }
            $this->beforeApplicationDestroyed(function () use ($original, $sandbox) {
                $this->app->usePublicPath($original);
                $resolved = realpath($sandbox);
                $root = realpath(storage_path('framework/testing'));
                if ($resolved && $root && str_starts_with($resolved, $root.DIRECTORY_SEPARATOR)) {
                    \Illuminate\Support\Facades\File::deleteDirectory($resolved);
                }
            });
        }
        return parent::seed($class);
    }

    /**
     * Chốt chặn an toàn: test dùng RefreshDatabase (migrate:fresh) nên chỉ được chạy
     * trên DB test riêng, tuyệt đối không được chạy trên DB đang phát triển.
     * Kiểm tra ngay lúc tạo ứng dụng, trước khi bất kỳ migration nào chạy.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$connection}.database");

        if ($database !== 'hgh_restaurant_test') {
            throw new \RuntimeException(
                "Từ chối chạy test: DB hiện tại là '{$database}', không phải 'hgh_restaurant_test'. "
                . 'Chạy `php artisan config:clear` và kiểm tra backend/phpunit.xml.'
            );
        }

        return $app;
    }
}
