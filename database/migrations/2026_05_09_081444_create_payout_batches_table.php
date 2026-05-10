<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payout_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('reference')->unique(); // BATCH-YYYYMMDD-XXXX
            $table->string('status'); // pending | processing | completed | failed | partial
            $table->unsignedInteger('total_settlements')->default(0);
            $table->unsignedInteger('processed_settlements')->default(0);
            $table->unsignedInteger('failed_settlements')->default(0);
            $table->decimal('total_amount', 20, 6)->default(0);
            $table->string('currency', 3)->default('USD');
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index(['period_start', 'period_end']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_batches');
    }
};
