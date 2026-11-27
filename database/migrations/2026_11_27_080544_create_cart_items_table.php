<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();

            // If a cart or a product is deleted, its cart items are deleted too
            $table->foreignId('cart_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();

            // How many of this product. The API enforces the 1 to 20 limit and the stock check.
            $table->unsignedSmallInteger('quantity')->default(1);

            $table->timestamps();

            // The same product can appear only once per cart (adding it again raises the quantity)
            $table->unique(['cart_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
    }
};
