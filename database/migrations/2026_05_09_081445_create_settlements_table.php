<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settlements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('agent_id');
            $table->uuid('vendor_id')->nullable(); // vendor receiving payout settlement
            $table->uuid('payout_batch_id')->nullable();

            $table->decimal('gross_amount', 20, 6); // total before deductions
            $table->decimal('fee_amount', 20, 6)->default(0); // platform fee deducted
            $table->decimal('net_amount', 20, 6); // what actually hits the wallet
            $table->string('currency', 3)->default('USD');

            $table->string('status'); // pending | processing | completed | failed | reversed
            $table->string('type'); // agent_commission | vendor_payout

            // Idempotency: unique key prevents duplicate settlement processing on retries
            $table->string('idempotency_key')->unique();

            $table->timestamp('period_start')->nullable(); // settlement covers commissions from...
            $table->timestamp('period_end')->nullable();   // ...to this date

            $table->timestamp('processed_at')->nullable();
            $table->string('failure_reason')->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);

            $table->json('meta')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('agent_id')->references('id')->on('agents');
            $table->foreign('payout_batch_id')->references('id')->on('payout_batches');

            $table->index(['agent_id', 'status']);
            $table->index(['status', 'created_at']);
            $table->index('payout_batch_id');
            $table->index(['period_start', 'period_end']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlements');
    }
};
