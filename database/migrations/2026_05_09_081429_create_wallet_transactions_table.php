<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // wallet_transactions are business-level events (commission_earned, settlement_paid, refund_reversed).
        // ledger_entries are the double-entry bookkeeping lines beneath each transaction.
        // This separation allows clean UI (show transactions) vs reliable accounting (sum ledger).
        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('wallet_id');
            $table->string('type'); // credit | debit
            $table->string('category');
            // commission_earned | settlement_paid | refund_reversed | commission_held
            // hold_released | hold_placed | manual_adjustment | withdrawal

            $table->decimal('amount', 20, 6);
            $table->decimal('balance_before', 20, 6); // snapshot for audit
            $table->decimal('balance_after', 20, 6);  // snapshot for audit
            $table->string('currency', 3)->default('USD');
            $table->string('status')->default('completed'); // completed | reversed | pending

            // Polymorphic source: what triggered this transaction
            $table->string('source_type')->nullable(); // Order | Commission | Refund | Settlement
            $table->uuid('source_id')->nullable();

            $table->string('description')->nullable();
            $table->string('idempotency_key')->unique(); // prevents duplicate transaction creation
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->foreign('wallet_id')->references('id')->on('wallets')->cascadeOnDelete();

            $table->index(['wallet_id', 'type']);
            $table->index(['wallet_id', 'category']);
            $table->index(['source_type', 'source_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_transactions');
    }
};
