<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // CRITICAL DESIGN DECISION:
        // Wallet balance columns (pending/available/hold) are CACHED aggregates maintained
        // via atomic transactions alongside ledger_entries inserts.
        // The source of truth is always ledger_entries — balance columns are for fast reads.
        // Reconciliation can rebuild balances by summing ledger_entries at any time.
        // All writes use SELECT FOR UPDATE to prevent concurrent modification.
        Schema::create('wallets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('owner_type'); // App\Models\Vendor | App\Models\Agent
            $table->uuid('owner_id');
            $table->string('currency', 3)->default('USD');

            // Cached balance aggregates — always kept in sync via atomic transactions
            $table->decimal('balance_pending', 20, 6)->default(0);   // earned, awaiting settlement
            $table->decimal('balance_available', 20, 6)->default(0); // settled, withdrawable
            $table->decimal('balance_on_hold', 20, 6)->default(0);   // frozen pending refund resolution

            $table->decimal('total_earned', 20, 6)->default(0);
            $table->decimal('total_withdrawn', 20, 6)->default(0);
            $table->decimal('total_refunded', 20, 6)->default(0);

            $table->string('status')->default('active'); // active | frozen | closed
            $table->timestamps();

            $table->unique(['owner_type', 'owner_id', 'currency']);
            $table->index(['owner_type', 'owner_id']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallets');
    }
};
