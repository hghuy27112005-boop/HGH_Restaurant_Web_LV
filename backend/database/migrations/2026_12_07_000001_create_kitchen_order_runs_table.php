<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kitchen_order_runs', function (Blueprint $table) {
            $table->string('order_id', 20)->primary();
            $table->foreign('order_id')->references('order_id')->on('orders')->cascadeOnDelete();
            $table->string('status', 32)->default('queued')->index();
            $table->timestamp('demand_at')->index();
            $table->timestamp('dispatched_at')->nullable();
            $table->foreignId('dispatched_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->json('stock_issue')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kitchen_order_runs');
    }
};
