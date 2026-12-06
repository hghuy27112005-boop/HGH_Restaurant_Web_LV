<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_delivery_transfer_payments', function (Blueprint $table) {
            $table->id('transfer_payment_id');
            $table->foreignId('transfer_id')->constrained('booking_delivery_transfers', 'transfer_id')->cascadeOnDelete();
            $table->enum('payment_method', ['vnpay']);
            $table->enum('payment_type', ['additional_charges', 'packaging_fee']);
            $table->unsignedInteger('amount');
            $table->unsignedInteger('provider_amount')->nullable();
            $table->enum('status', ['pending', 'paid', 'failed', 'refund_pending', 'refunded'])->default('pending');
            $table->string('idempotency_key', 120)->unique();
            $table->string('txn_ref', 80)->nullable()->unique();
            $table->string('provider_transaction_no', 50)->nullable();
            $table->string('refund_reference', 100)->nullable();
            $table->string('create_date', 14)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->foreignId('refunded_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamps();
            $table->index(['transfer_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_delivery_transfer_payments');
    }
};
