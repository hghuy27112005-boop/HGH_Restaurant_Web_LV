<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_photos', function (Blueprint $table) {
            $table->id();
            $table->integer('table_number')->nullable();
            $table->foreignId('restaurant_table_id')->nullable()->constrained('restaurant_tables', 'restaurant_table_id');
            $table->foreignId('table_type_id')->nullable()->constrained('table_types', 'table_type_id')->cascadeOnDelete();
            $table->unsignedSmallInteger('table_capacity')->nullable();
            $table->string('path');
            $table->string('caption_vi');
            $table->string('caption_en');
            $table->boolean('is_illustration')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_photos');
    }
};
