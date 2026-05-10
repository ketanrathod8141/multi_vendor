<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Commission rules define how commissions are computed.
        // The strategy pattern in code maps rule_type to a concrete calculator.
        // Adding new commission strategies requires no schema change — just a new rule_type value
        // and a new Strategy class. Priority determines which rule wins when multiple apply.
        Schema::create('commission_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('rule_type'); // percentage | fixed | tiered | category_percentage
            $table->string('scope_type'); // global | vendor | agent | category
            $table->uuid('scope_id')->nullable(); // points to vendor_id or agent_id when scoped

            // Rate fields — only relevant ones populated per rule_type
            $table->decimal('rate', 10, 6)->nullable(); // percentage rate (e.g. 5.000000 = 5%)
            $table->decimal('fixed_amount', 20, 6)->nullable(); // flat fee
            $table->json('tier_config')->nullable(); // for tiered rules: [{min:0,max:1000,rate:5},{min:1001,...}]

            $table->unsignedSmallInteger('priority')->default(100); // lower = higher priority
            $table->boolean('is_active')->default(true);
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['scope_type', 'scope_id']);
            $table->index(['rule_type', 'is_active']);
            $table->index('priority');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_rules');
    }
};
