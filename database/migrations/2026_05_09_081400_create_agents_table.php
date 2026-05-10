<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('status')->default('active'); // active, suspended, inactive
            $table->string('tier')->default('standard'); // standard, silver, gold, platinum
            $table->unsignedBigInteger('total_orders')->default(0); // for tier computation cache
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index('tier');
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agents');
    }
};
