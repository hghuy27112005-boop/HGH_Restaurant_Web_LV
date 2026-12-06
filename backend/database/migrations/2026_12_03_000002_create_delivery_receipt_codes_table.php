<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_receipt_codes', function (Blueprint $table) {
            $table->id();
            $table->string('delivery_id', 20)->unique();
            $table->foreign('delivery_id')->references('delivery_id')->on('deliveries')->cascadeOnDelete();
            $table->string('code_hash', 255);
            $table->unsignedSmallInteger('generation')->default(1);
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->timestamp('sent_at');
            $table->timestamp('expires_at');
            $table->timestamp('invalidated_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->unsignedBigInteger('last_actor_id')->nullable();
            $table->foreign('last_actor_id')->references('user_id')->on('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['expires_at', 'invalidated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_receipt_codes');
    }
};
