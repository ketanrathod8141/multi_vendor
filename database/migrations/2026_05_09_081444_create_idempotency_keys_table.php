<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Idempotency keys are the last line of defense against duplicate processing.
        // Pattern: client sends Idempotency-Key header. If we've seen it, return cached response.
        // Keys expire after 24h — client must use a new key for genuinely new operations.
        // The DB unique constraint on `key` ensures even a race condition between two requests
        // with the same key results in exactly one processing (the second will fail to INSERT).
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('key')->unique();
            $table->string('action'); // create_order | create_refund | trigger_settlement | etc.
            $table->json('request_hash')->nullable(); // hash of request payload for mismatch detection
            $table->json('response')->nullable(); // cached response to replay on duplicate requests
            $table->string('status'); // processing | completed | failed
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index('expires_at'); // for cleanup jobs
            $table->index(['key', 'action']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
