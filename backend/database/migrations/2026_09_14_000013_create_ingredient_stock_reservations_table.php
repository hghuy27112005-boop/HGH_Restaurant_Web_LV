<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredient_stock_reservations', function (Blueprint $table) {
            $table->id('reservation_id');
            $table->string('order_id', 20);
            $table->foreign('order_id')->references('order_id')->on('orders')->restrictOnDelete();
            $table->foreignId('ingredient_id')->constrained('ingredients', 'ingredient_id')->restrictOnDelete();
            $table->string('unit_code', 12);
            $table->decimal('quantity', 18, 3);
            $table->string('status', 16)->default('active')->index();
            $table->foreignId('reserved_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->string('release_reason', 500)->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->foreignId('consumed_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->index(['ingredient_id', 'status'], 'idx_reservation_ingredient_status');
            $table->index(['order_id', 'status'], 'idx_reservation_order_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingredient_stock_reservations');
    }
};
