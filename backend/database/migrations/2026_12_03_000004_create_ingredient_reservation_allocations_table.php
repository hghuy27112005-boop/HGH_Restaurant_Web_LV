<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredient_reservation_allocations', function (Blueprint $table) {
            $table->id('allocation_id');
            $table->foreignId('reservation_id')->constrained('ingredient_stock_reservations', 'reservation_id')->restrictOnDelete();
            $table->foreignId('inventory_lot_id')->constrained('ingredient_stock_lots', 'inventory_lot_id')->restrictOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained('order_items', 'order_item_id')->restrictOnDelete();
            $table->decimal('quantity', 18, 3);
            $table->decimal('cost_per_stock_unit_snapshot', 18, 6)->nullable();
            $table->decimal('held_available_before', 24, 3)->nullable();
            $table->decimal('held_available_after', 24, 3)->nullable();
            $table->decimal('released_available_before', 24, 3)->nullable();
            $table->decimal('released_available_after', 24, 3)->nullable();
            $table->string('status', 16)->default('active')->index();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->unique(['reservation_id', 'inventory_lot_id', 'order_item_id'], 'uq_reservation_lot_item');
            $table->index(['inventory_lot_id', 'status'], 'idx_lot_allocation_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingredient_reservation_allocations');
    }
};
