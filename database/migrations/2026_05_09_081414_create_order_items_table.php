<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id');
            $table->string('product_id')->nullable(); // external product reference
            $table->string('name');
            $table->string('sku')->nullable();
            $table->string('category')->nullable(); // for category-based commission rules
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 20, 6);
            $table->decimal('total_price', 20, 6);
            $table->decimal('refunded_quantity', 10, 4)->default(0);
            $table->decimal('refunded_amount', 20, 6)->default(0);
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();

            $table->index(['order_id']);
            $table->index(['category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
