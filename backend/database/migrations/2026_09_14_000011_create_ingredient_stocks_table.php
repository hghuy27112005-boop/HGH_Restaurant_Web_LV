<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredient_stocks', function (Blueprint $table) {
            $table->id('ingredient_stock_id');
            $table->foreignId('ingredient_id')->constrained('ingredients', 'ingredient_id')->restrictOnDelete();
            $table->string('unit_code', 12);
            $table->string('ingredient_key', 255);
            $table->string('ingredient_name', 255)->nullable();
            $table->decimal('quantity_left', 18, 3)->default(0);
            $table->timestamps();
            $table->unique(['ingredient_id', 'unit_code'], 'uq_ingredient_stock_unit');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingredient_stocks');
    }
};
