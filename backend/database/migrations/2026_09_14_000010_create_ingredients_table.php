<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredients', function (Blueprint $table) {
            $table->id('ingredient_id');
            $table->string('ingredient_key', 255)->unique();
            $table->string('ingredient_name', 255)->nullable();
            $table->string('ingredient_group', 80)->default('other')->index();
            $table->string('ingredient_name_vi', 255)->nullable();
            $table->json('aliases')->nullable();
            $table->boolean('is_add_on')->default(false)->index();
            $table->boolean('is_active')->default(true)->index();
            $table->boolean('is_discontinued')->default(false)->index();
            $table->decimal('minimum_stock', 18, 3)->default(0);
            $table->unsignedInteger('expiry_warning_days')->default(30);
            $table->string('quantity_category', 24)->default('fixed')->index();
            $table->string('quantity_unit', 12)->nullable();
            $table->string('stock_kind', 12)->nullable();
            $table->string('approval_status', 16)->default('pending')->index();
            $table->string('purchase_unit', 32)->nullable();
            $table->decimal('purchase_to_stock_factor', 14, 4)->nullable();
            $table->string('preparation_basis', 24)->nullable();
            $table->decimal('yield_percent', 6, 3)->nullable();
            $table->decimal('cost_per_unit', 12, 4)->nullable();
            $table->decimal('quantity_step', 10, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingredients');
    }
};
