<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\File;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->synchronizeDishImages();

        // 2. Clear old data safely (reverse order of foreign keys)
        // Dùng TRUNCATE ... RESTART IDENTITY CASCADE thay cho delete() để:
        //   - Xóa hết dữ liệu cũ
        //   - Reset lại sequence/auto-increment về 1 (delete() không làm việc này,
        //     khiến id bị nhảy số như 5, 6, 7,... khi seed lại nhiều lần)
        DB::statement('SET session_replication_role = replica;'); // Disable FK checks in PostgreSQL temporarily

        $tablesToTruncate = [
            'reviews',
            'recommendation_exclusions',
            'ingredient_stock_reservations',
            'ingredient_stock_transactions',
            'ingredient_stocks',
            'ingredients',
            'kitchen_order_runs',
            'order_items',
            'deliveries',
            'booking_tables',
            'bills',
            'orders',
            'sale_off_events',
            'dishes',
            'dish_types',
            'restaurant_tables',
            'table_types',
            'users',
        ];

        foreach ($tablesToTruncate as $table) {
            DB::statement("TRUNCATE TABLE {$table} RESTART IDENTITY CASCADE;");
        }

        DB::statement('SET session_replication_role = DEFAULT;'); 

        $avatarsPath = public_path('avatars');
        if (File::exists($avatarsPath)) {
            File::deleteDirectory($avatarsPath);
        }
        File::makeDirectory($avatarsPath, 0755, true);

        $chatPicturesPath = public_path('chat_pictures');
        if (File::exists($chatPicturesPath)) {
            File::cleanDirectory($chatPicturesPath);
        }

        // 3. Seed Users
        //    - user_id 1001-1008: admin + tài khoản demo, gồm shipper và bếp
        //    - user_id 1-100    : 100 user seed (user001 → user100)
        $passwordHash = Hash::make('password'); // dùng chung 1 hash cho nhanh (cùng mật khẩu "password")
        $now = now();

        $userRows = [];

        $demoAccounts = [
            ['admin', 'admin'],
            ['DemoVoter01', 'user'],
            ['DemoVoter02', 'user'],
            ['DemoVoter03', 'user'],
            ['DemoVoter04', 'user'],
            ['DemoCustomer05', 'user'],
            ['DemoCourier', 'staff'],
            ['DemoKitchen', 'kitchen'],
        ];
        foreach ($demoAccounts as $i => [$username, $role]) {
            $userRows[] = [
                'user_id' => 1001 + $i,
                'username' => $username,
                'email' => $username . '@gmail.com',
                'password_hash' => $passwordHash,
                'tele_number' => '099' . ($i + 1) . '456789',
                'role' => $role,
                'created_at' => $now,
            ];
        }

        for ($n = 1; $n <= 100; $n++) {
            $stt = $n;
            $userRows[] = [
                'user_id' => $n,
                'username' => sprintf('user%03d', $stt),
                'email' => sprintf('user%03d@gmail.com', $stt),
                'password_hash' => $passwordHash,
                'tele_number' => sprintf('090%07d', $stt),
                'role' => 'user',
                'created_at' => $now,
            ];
        }

        DB::table('users')->insert($userRows);

        DB::table('user_order_task_permissions')->insert([
            'user_id' => 1007,
            'permissions' => json_encode(['courier'], JSON_THROW_ON_ERROR),
            'updated_by' => 1001,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Đã chèn user_id thủ công nên phải đồng bộ lại sequence.
        DB::statement("SELECT setval(pg_get_serial_sequence('users', 'user_id'), (SELECT MAX(user_id) FROM users))");

        // 4. Seed the 27-table layout (four floors, 144 seats).
        $this->call(RestaurantTablesSeeder::class);

        // 5. Seed the restaurant's eight menu categories.
        DB::table('dish_types')->insert([
            ['type_id' => 1, 'type_name' => 'Cơm & bánh', 'supports_tiered_portions' => true],
            ['type_id' => 2, 'type_name' => 'Xào & mặn', 'supports_tiered_portions' => true],
            ['type_id' => 3, 'type_name' => 'Sợi', 'supports_tiered_portions' => true],
            ['type_id' => 4, 'type_name' => 'Canh & súp', 'supports_tiered_portions' => true],
            ['type_id' => 5, 'type_name' => 'Hầm & lẩu', 'supports_tiered_portions' => true],
            ['type_id' => 6, 'type_name' => 'Chiên', 'supports_tiered_portions' => true],
            ['type_id' => 7, 'type_name' => 'Gỏi & rau', 'supports_tiered_portions' => true],
            ['type_id' => 8, 'type_name' => 'Nước & chè', 'supports_tiered_portions' => false],
        ]);
        DB::statement("SELECT setval(pg_get_serial_sequence('dish_types', 'type_id'), (SELECT MAX(type_id) FROM dish_types))");

        // 6. Seed 30 bilingual dishes with the eight restaurant categories.
        $dishRows = require __DIR__ . '/DishCatalog.php';
        DB::table('dishes')->insert($dishRows);
        DB::statement("SELECT setval(pg_get_serial_sequence('dishes', 'dish_id'), (SELECT MAX(dish_id) FROM dishes))");

        // 7. Seed the bilingual ingredient inventory and each dish's persisted ingredient roles.
        $this->call(BilingualRecipeIngredientSeeder::class);
        $this->call(TieredDishPricingSeeder::class);
        // Opening stock precedes the dated inventory walkthrough. Restore the real seed clock afterward.
        \Illuminate\Support\Facades\Date::withTestNow(now()->copy()->startOfYear()->subDay(), fn () => $this->call(DemoMenuReadySeeder::class));

        $this->call(SaleOffEventSeeder::class);
        $this->call(OrdersSeeder::class);
        $this->call(InventoryShowcaseSeeder::class);
        $this->call(DemoCourierSeeder::class);
        $this->call(ReviewsSeeder::class);
        $this->call(DishProposalsSeeder::class);
        $this->call(DishProposalVotesSeeder::class);

        app(\App\Services\DishRankingService::class)->recompute();

        $this->command->info('✅ CSDL mới đã được seed thành công với dữ liệu của bạn!');
    }

    private function synchronizeDishImages(): void
    {
        $dishPath = public_path('dishes');
        $sourcePath = public_path('pics');
        $files = [];

        $filenames = ['00.jpg'];
        foreach (range(1, 30) as $number) {
            $filenames[] = $number . '.jpg';
        }

        if (count($filenames) !== 31) {
            throw new \RuntimeException('The dish image seed must contain 00.jpg and images 1.jpg through 30.jpg.');
        }

        foreach ($filenames as $filename) {
            $source = $sourcePath . DIRECTORY_SEPARATOR . $filename;
            if (!is_file($source) || filesize($source) === 0) {
                throw new \RuntimeException("Missing required original dish image: {$filename}");
            }
            $files[$filename] = $source;
        }

        if (!is_dir($dishPath) && !mkdir($dishPath, 0755, true) && !is_dir($dishPath)) {
            throw new \RuntimeException('Unable to create the dishes image directory.');
        }

        $stagingPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dish-seed-' . bin2hex(random_bytes(8));
        if (!mkdir($stagingPath, 0755, true)) {
            throw new \RuntimeException('Unable to create a temporary directory for original dish images.');
        }

        try {
            foreach ($files as $filename => $source) {
                if (!copy($source, $stagingPath . DIRECTORY_SEPARATOR . $filename)) {
                    throw new \RuntimeException("Unable to stage original dish image: {$filename}");
                }
            }

            foreach (File::files($dishPath) as $existingFile) {
                $mimeType = File::mimeType($existingFile->getPathname());
                if (
                    str_starts_with((string) $mimeType, 'image/')
                    || in_array(strtolower($existingFile->getExtension()), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'], true)
                ) {
                    File::delete($existingFile->getPathname());
                }
            }

            foreach (array_keys($files) as $filename) {
                if (!copy($stagingPath . DIRECTORY_SEPARATOR . $filename, $dishPath . DIRECTORY_SEPARATOR . $filename)) {
                    throw new \RuntimeException("Unable to restore original dish image: {$filename}");
                }
            }
        } finally {
            File::deleteDirectory($stagingPath);
        }
    }
}
