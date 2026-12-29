<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fampay_email_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('matched_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('message_id', 255);
            $table->string('utr', 64);
            $table->string('provider_txn_id', 80)->nullable();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('INR');
            $table->string('sender_email', 255);
            $table->string('order_note', 191)->nullable();
            $table->boolean('dkim_verified')->default(false);
            $table->boolean('spf_verified')->default(false);
            $table->timestamp('occurred_at');
            $table->timestamp('received_at');
            $table->timestamp('matched_at')->nullable();
            $table->json('raw_metadata')->nullable();
            $table->timestamps();

            $table->unique(['payment_account_id', 'message_id'], 'fampay_email_account_message_unique');
            $table->unique(['payment_account_id', 'utr'], 'fampay_email_account_utr_unique');
            $table->unique('matched_order_id', 'fampay_email_matched_order_unique');
            $table->index(['payment_account_id', 'matched_order_id', 'amount', 'occurred_at'], 'fampay_email_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fampay_email_receipts');
    }
};
