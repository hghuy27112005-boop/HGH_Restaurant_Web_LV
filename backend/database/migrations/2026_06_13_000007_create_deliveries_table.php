<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliveries', function (Blueprint $table) {
            $table->string('delivery_id', 20)->primary();
            $table->string('order_id', 20)->unique();
            $table->foreign('order_id')->references('order_id')->on('orders')->onDelete('cascade');
            $table->text('address');
            $table->decimal('distance_km', 8, 2)->nullable();
            $table->integer('estimated_duration_minutes')->nullable();
            $table->time('preferred_delivery_time')->nullable();
            $table->integer('shipping_fee')->nullable();
            $table->decimal('destination_lat', 10, 7)->nullable();
            $table->decimal('destination_lng', 10, 7)->nullable();
            $table->enum('D_payment_status', ['unpaid', 'paid', 'refund_pending', 'refunded'])->default('unpaid');
            $table->enum('delivery_status', ['waiting_payment', 'awaiting_review', 'scheduled', 'preparing', 'ready_for_pickup', 'shipping', 'awaiting_receipt_otp', 'awaiting_customer', 'delivery_exception', 'completed', 'failed', 'cancelled'])->default('waiting_payment');
            $table->string('rejection_reason')->nullable();
            $table->unsignedBigInteger('courier_user_id')->nullable();
            $table->foreign('courier_user_id')->references('user_id')->on('users')->nullOnDelete();
            $table->timestamp('courier_assigned_at')->nullable();
            $table->timestamp('courier_received_at')->nullable();
            $table->timestamp('courier_arrived_at')->nullable();
            $table->timestamp('courier_fee_collected_at')->nullable();
            $table->foreignId('courier_fee_collected_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('preparation_estimated_at')->nullable();
            $table->timestamp('preparation_started_at')->nullable();
            $table->timestamp('prep_confirmed_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('handoff_at')->nullable();
            $table->timestamp('cooking_at')->nullable();
            $table->timestamp('ship_at')->nullable();
            $table->timestamp('delivery_started_at')->nullable();
            $table->timestamp('estimated_completion_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deliveries');
    }
};
