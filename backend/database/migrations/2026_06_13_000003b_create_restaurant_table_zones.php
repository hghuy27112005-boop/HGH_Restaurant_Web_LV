<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_table_zones', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('floor');
            $table->string('zone_code', 20);
            $table->unsignedSmallInteger('row_count')->default(1);
            $table->unsignedSmallInteger('column_count')->default(3);
            $table->unique(['floor', 'zone_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_table_zones');
    }
};
