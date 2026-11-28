<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();

            // If an order is deleted, its items go with it
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();

            // A product that appears in an order cannot be deleted (archive it instead)
            $table->foreignId('product_id')->constrained()->restrictOnDelete();

            // A copy of the product details at purchase time
            $table->string('product_name');
            $table->string('product_sku')->nullable();
            $table->decimal('unit_price', 10, 2);
            $table->unsignedSmallInteger('quantity');
            $table->decimal('line_total', 10, 2);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
