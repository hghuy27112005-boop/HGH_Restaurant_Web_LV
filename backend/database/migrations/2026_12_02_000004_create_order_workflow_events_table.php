<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_workflow_events', function (Blueprint $table) {
            $table->id('workflow_event_id');
            $table->string('order_id', 20);
            $table->foreign('order_id')->references('order_id')->on('orders')->cascadeOnDelete();
            $table->string('target_type', 20);
            $table->string('target_id', 40);
            $table->string('action', 40);
            $table->string('from_state', 40)->nullable();
            $table->string('to_state', 40)->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['order_id', 'created_at']);
            $table->index(['target_type', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_workflow_events');
    }
};
