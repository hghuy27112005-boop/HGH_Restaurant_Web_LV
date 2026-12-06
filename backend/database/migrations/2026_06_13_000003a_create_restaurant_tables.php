<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_tables', function (Blueprint $table) {
            $table->id('restaurant_table_id');
            $table->integer('table_number')->nullable()->unique();
            $table->boolean('is_active')->default(true);

            $table->foreignId('table_type_id')
                ->constrained('table_types', 'table_type_id');

            $table->string('area_vi')->nullable();
            $table->string('area_en')->nullable();
            $table->text('description_vi')->nullable();
            $table->text('description_en')->nullable();
            $table->unsignedSmallInteger('floor')->nullable();
            $table->string('zone_code', 20)->nullable();
            $table->unsignedSmallInteger('map_x')->nullable();
            $table->unsignedSmallInteger('map_y')->nullable();

            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->index(['table_number', 'is_active']);
        });

        // Dữ liệu table_types / restaurant_tables được nạp bởi DatabaseSeeder (cần chạy --seed).
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_tables');
    }
};
