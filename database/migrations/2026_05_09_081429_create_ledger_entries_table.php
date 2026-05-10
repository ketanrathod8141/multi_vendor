<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ledger entries are IMMUTABLE. They are never updated or deleted.
        // Each financial event creates one or more paired debit/credit entries.
        // Summing all entries for a wallet reconstructs exact balance at any point in time.
        // This is the foundation of financial auditability and reconciliation.
        //
        // Why not just update wallet.balance?
        // Without a ledger: if a race condition corrupts balance_available, you cannot detect it.
        // With a ledger: SUM(ledger_entries WHERE wallet_id=X) must equal wallet.balance_available.
        // Any divergence immediately signals a bug or attack.
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('wallet_id');
            $table->uuid('wallet_transaction_id')->nullable();

            $table->string('entry_type'); // debit | credit
            $table->string('balance_type'); // pending | available | on_hold

            $table->decimal('amount', 20, 6); // always positive; entry_type determines direction
            $table->decimal('running_balance', 20, 6); // balance of this balance_type after this entry

            $table->string('currency', 3)->default('USD');
            $table->string('description')->nullable();

            // What caused this entry — for reconciliation queries
            $table->string('causeable_type')->nullable();
            $table->uuid('causeable_id')->nullable();

            $table->timestamp('created_at'); // no updated_at — immutable
            $table->unsignedBigInteger('sequence')->default(0); // monotonically increasing per wallet

            $table->foreign('wallet_id')->references('id')->on('wallets');

            $table->index(['wallet_id', 'balance_type', 'created_at']);
            $table->index(['wallet_id', 'sequence']);
            $table->index(['causeable_type', 'causeable_id']);
            $table->index('wallet_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
