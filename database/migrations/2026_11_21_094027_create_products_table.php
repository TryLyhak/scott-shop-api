<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();

            // A category that still has products cannot be deleted
            $table->foreignId('category_id')->constrained()->restrictOnDelete();

            $table->string('name');                          // English name
            $table->string('name_km')->nullable();           // Khmer name
            $table->string('slug')->unique();                // used in URLs
            $table->text('description')->nullable();
            $table->text('description_km')->nullable();
            $table->string('brand')->nullable();

            // Price used when the product has no variants
            $table->decimal('price', 10, 2);
            $table->decimal('sale_price', 10, 2)->nullable(); // discounted price, if any

            // Stock details used when the product has no variants
            $table->string('sku')->nullable()->unique();
            $table->unsignedInteger('stock_quantity')->default(0);
            $table->unsignedInteger('low_stock_threshold')->default(5); // warn staff below this

            $table->boolean('has_variants')->default(false); // true = price/stock live on variants
            $table->boolean('is_featured')->default(false);  // shown on the homepage
            $table->string('status', 20)->default('draft');  // draft, active or archived

            $table->timestamps();

            // Speed up common shop queries
            $table->index(['status', 'category_id']);
            $table->index('is_featured');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
