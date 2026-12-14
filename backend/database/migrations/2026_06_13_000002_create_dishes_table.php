<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dishes', function (Blueprint $table) {
            $table->id('dish_id');
            $table->foreignId('type_id')->constrained('dish_types', 'type_id');
            // Several historical/hidden dishes may share a name; the menu only
            // prevents active duplicates at the application layer.
            $table->string('dish_name', 255)->nullable()->index();
            $table->string('dish_name_en', 255)->nullable();
            $table->text('image_url');
            $table->decimal('price', 10, 2)->default(30000);
            $table->boolean('is_bestseller')->default(false);
            $table->boolean('is_active')->default(true)->after('is_bestseller');
            $table->text('ingredients')->nullable();
            $table->text('ingredients_en')->nullable();
            $table->text('recipe_instructions')->nullable();
            $table->text('recipe_instructions_en')->nullable();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dishes');
    }
};
