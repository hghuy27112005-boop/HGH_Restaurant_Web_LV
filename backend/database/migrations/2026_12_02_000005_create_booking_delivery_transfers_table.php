<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_delivery_transfers', function (Blueprint $table) {
            $table->id('transfer_id');
            $table->string('order_id', 20)->unique();
            $table->foreign('order_id')->references('order_id')->on('orders')->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users', 'user_id');
            $table->enum('status', ['awaiting_dispatch', 'accepted', 'rejected', 'expired', 'cancelled']);
            $table->text('address');
            $table->decimal('distance_km', 8, 2)->nullable();
            $table->integer('estimated_duration_minutes');
            $table->decimal('destination_lat', 10, 7)->nullable();
            $table->decimal('destination_lng', 10, 7)->nullable();
            $table->timestamp('deadline_at');
            $table->foreignId('reviewed_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->text('request_reason')->nullable();
            $table->string('previous_booking_status', 40)->nullable();
            $table->timestamp('estimated_delivery_start_at')->nullable();
            $table->timestamp('estimated_arrival_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'deadline_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_delivery_transfers');
    }
};
