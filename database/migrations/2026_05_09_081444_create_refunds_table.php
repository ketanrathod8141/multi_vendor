<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id');
            $table->foreignId('requested_by')->constrained('users'); // admin who triggered refund
            $table->string('type'); // full | partial
            $table->string('reason');
            // customer_request | product_defect | shipping_issue | fraud | duplicate_charge | other

            $table->decimal('requested_amount', 20, 6);
            $table->decimal('approved_amount', 20, 6)->nullable();
            $table->decimal('commission_reversed_amount', 20, 6)->default(0);
            $table->string('currency', 3)->default('USD');

            $table->string('status'); // pending | approved | processing | completed | rejected | failed

            // Idempotency: prevents duplicate refund processing on retries
            $table->string('idempotency_key')->unique();

            // Refund line items — which specific order items are being refunded
            $table->json('line_items')->nullable(); // [{order_item_id, quantity, amount}]

            $table->text('notes')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->string('failure_reason')->nullable();

            $table->json('meta')->nullable();
            $table->timestamps();

            $table->foreign('order_id')->references('id')->on('orders');

            $table->index(['order_id', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
