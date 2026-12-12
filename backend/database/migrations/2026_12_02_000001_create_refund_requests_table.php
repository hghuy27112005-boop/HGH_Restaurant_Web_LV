<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refund_requests', function (Blueprint $table) {
            $table->id('refund_request_id');
            $table->string('order_id', 20)->unique();
            $table->foreign('order_id')->references('order_id')->on('orders')->onDelete('cascade');
            $table->foreignId('user_id')->constrained('users', 'user_id')->onDelete('cascade');
            $table->enum('refund_method', ['vnpay']);
            $table->enum('status', ['cancellation_pending', 'pending', 'processing', 'refunded', 'refund_received', 'failed'])->default('pending');
            $table->decimal('amount', 12, 2);
            $table->boolean('customer_cancelled')->default(false);
            $table->string('source_payment_method', 50);
            $table->string('request_reason', 500)->nullable();
            $table->string('bank_account_number', 40)->nullable();
            $table->string('bank_name', 120)->nullable();
            $table->string('account_holder_name', 120)->nullable();
            $table->string('idempotency_key', 120)->unique();
            $table->string('payment_reference', 120)->nullable();
            $table->string('failure_reason', 500)->nullable();
            $table->foreignId('requested_by')->constrained('users', 'user_id');
            $table->foreignId('processed_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->foreignId('refunded_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'requested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_requests');
    }
};
