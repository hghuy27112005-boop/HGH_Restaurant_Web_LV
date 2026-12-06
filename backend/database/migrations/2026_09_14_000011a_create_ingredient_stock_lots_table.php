<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredient_stock_lots', function (Blueprint $table) {
            $table->id('inventory_lot_id');
            $table->foreignId('ingredient_stock_id')->constrained('ingredient_stocks', 'ingredient_stock_id')->restrictOnDelete();
            $table->string('lot_type', 24)->default('purchase')->index();
            $table->string('batch_code', 100)->nullable()->index();
            $table->timestamp('received_at')->index();
            $table->date('expiry_date')->nullable()->index();
            $table->decimal('purchase_quantity', 14, 3)->nullable();
            $table->string('purchase_unit', 32)->nullable();
            $table->decimal('purchase_to_stock_factor', 14, 4)->nullable();
            $table->decimal('purchase_cost', 14, 2)->nullable();
            $table->decimal('quantity_received', 14, 3);
            $table->decimal('quantity_remaining', 14, 3);
            $table->decimal('cost_per_stock_unit', 14, 4)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamps();
            $table->index(['ingredient_stock_id', 'expiry_date', 'received_at'], 'idx_stock_lots_fefo');
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('ingredient_stock_lots');
    }
};
