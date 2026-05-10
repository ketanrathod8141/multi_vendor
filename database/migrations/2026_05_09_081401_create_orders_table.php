<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number')->unique(); // ORD-XXXXXX human-readable reference
            $table->uuid('vendor_id');
            $table->uuid('agent_id')->nullable(); // nullable: direct orders without agent
            $table->foreignId('customer_id')->nullable()->constrained('users');
            $table->string('status')->default('pending');
            // pending | confirmed | processing | shipped | delivered | completed | cancelled | refunded | partially_refunded

            // Monetary columns use DECIMAL(20,6) for precision — never float
            // Storing in smallest currency unit (cents) as integer is equally valid
            // but DECIMAL allows natural human-readable amounts and is MySQL-safe
            $table->decimal('subtotal', 20, 6)->default(0);
            $table->decimal('tax_amount', 20, 6)->default(0);
            $table->decimal('discount_amount', 20, 6)->default(0);
            $table->decimal('total_amount', 20, 6)->default(0);
            $table->decimal('refunded_amount', 20, 6)->default(0);
            $table->string('currency', 3)->default('USD');

            $table->string('idempotency_key')->unique()->nullable(); // client-provided idempotency

            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('vendor_id')->references('id')->on('vendors');
            $table->foreign('agent_id')->references('id')->on('agents');

            $table->index(['vendor_id', 'status']);
            $table->index(['agent_id', 'status']);
            $table->index(['status', 'created_at']);
            $table->index('completed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
