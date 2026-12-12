<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_documents', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('kind', 12)->index();
            $table->string('status', 16)->default('draft')->index();
            $table->uuid('request_key')->unique();
            $table->string('order_id', 20)->nullable()->unique();
            $table->foreign('order_id')->references('order_id')->on('orders')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users', 'user_id')->restrictOnDelete();
            $table->dateTime('document_date');
            $table->string('reason', 500)->nullable();
            $table->foreignId('reverses_document_id')->nullable()->unique()->constrained('stock_documents')->restrictOnDelete();
            $table->json('draft_items')->nullable();
            $table->decimal('total', 18, 2)->default(0);
            $table->boolean('cost_complete')->default(true);
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->index(['kind', 'status', 'document_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_documents');
    }
};
