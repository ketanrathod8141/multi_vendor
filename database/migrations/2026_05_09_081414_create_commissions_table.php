<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Commission records are immutable once created.
        // Reversals create new negative commission records — we never UPDATE amount.
        // This gives us a full audit trail and makes reconciliation straightforward.
        Schema::create('commissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id');
            $table->uuid('order_item_id')->nullable(); // line-item level tracking
            $table->uuid('agent_id');
            $table->uuid('vendor_id');
            $table->uuid('commission_rule_id')->nullable();

            $table->decimal('order_amount', 20, 6); // base amount commission was calculated on
            $table->decimal('rate', 10, 6)->nullable(); // snapshot of rate at calculation time
            $table->decimal('amount', 20, 6); // final commission amount (can be negative for reversal)
            $table->string('currency', 3)->default('USD');

            $table->string('type'); // earned | reversed | adjusted
            $table->string('status'); // pending | approved | settled | cancelled | reversed

            // Reversal tracking: if this commission reverses another, points to original
            $table->uuid('reversal_of')->nullable();
            $table->uuid('refund_id')->nullable(); // populated when reversed due to refund

            $table->timestamp('settled_at')->nullable();
            $table->uuid('settlement_id')->nullable();

            $table->json('meta')->nullable();
            $table->timestamps();

            $table->foreign('order_id')->references('id')->on('orders');
            $table->foreign('agent_id')->references('id')->on('agents');
            $table->foreign('vendor_id')->references('id')->on('vendors');

            $table->index(['agent_id', 'status']);
            $table->index(['vendor_id', 'status']);
            $table->index(['order_id']);
            $table->index(['status', 'type']);
            $table->index('settlement_id');
            $table->index('reversal_of');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commissions');
    }
};
