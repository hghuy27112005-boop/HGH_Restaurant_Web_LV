<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_document_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('stock_documents')->restrictOnDelete();
            $table->foreignId('transaction_id')->unique()->constrained('ingredient_stock_transactions', 'ingredient_transaction_id')->restrictOnDelete();
            $table->foreignId('ingredient_id')->constrained('ingredients', 'ingredient_id')->restrictOnDelete();
            $table->foreignId('inventory_lot_id')->constrained('ingredient_stock_lots', 'inventory_lot_id')->restrictOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained('order_items', 'order_item_id')->restrictOnDelete();
            $table->string('name_vi');
            $table->string('name_en');
            $table->string('ingredient_code');
            $table->string('batch_code')->nullable();
            $table->string('unit', 32);
            $table->decimal('document_quantity', 24, 9)->nullable();
            $table->decimal('actual_quantity', 24, 9);
            $table->decimal('stock_quantity', 18, 3);
            $table->decimal('unit_price', 18, 6)->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_document_items');
    }
};
