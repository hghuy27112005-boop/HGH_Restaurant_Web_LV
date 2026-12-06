<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredient_stock_transactions', function (Blueprint $table) {
            $table->id('ingredient_transaction_id');
            $table->string('order_id', 20)->nullable();
            $table->foreign('order_id')->references('order_id')->on('orders')->nullOnDelete();
            $table->foreignId('ingredient_stock_id')->constrained('ingredient_stocks', 'ingredient_stock_id')->restrictOnDelete();
            $table->unsignedBigInteger('inventory_lot_id')->nullable()->index();
            $table->foreign('inventory_lot_id')->references('inventory_lot_id')->on('ingredient_stock_lots')->restrictOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->string('transaction_type', 24)->index();
            $table->string('unit_code', 12);
            $table->decimal('quantity', 14, 3);
            $table->decimal('cost_per_stock_unit', 14, 4)->nullable();
            $table->decimal('quantity_before', 14, 3);
            $table->decimal('quantity_after', 14, 3);
            $table->string('reason', 500)->nullable();
            $table->string('reference_code', 100)->nullable()->index();
            $table->unsignedBigInteger('reverses_transaction_id')->nullable()->index();
            $table->string('ingredient_name', 255)->nullable();
            $table->decimal('quantity_deducted', 14, 3);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingredient_stock_transactions');
    }
};
