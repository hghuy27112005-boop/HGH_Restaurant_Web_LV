<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->id('order_item_id');
            $table->string('order_id', 20);
            $table->foreign('order_id')->references('order_id')->on('orders')->onDelete('cascade');
            $table->foreignId('dish_id')->constrained('dishes', 'dish_id');
            $table->integer('quantity'); // Should be > 0 checked in code
            $table->integer('prepared_quantity')->default(0);
            $table->decimal('unit_price', 10, 2)->default(30000);
            $table->string('price_tier', 16)->default('standard');
            $table->json('ingredient_quantities_snapshot')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->unique(['order_id', 'dish_id', 'price_tier'], 'uq_order_dish_price_tier');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
