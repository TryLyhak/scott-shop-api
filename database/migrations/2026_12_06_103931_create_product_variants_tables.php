<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The library of option types shared by all products: Size, Color, Storage...
        Schema::create('attributes', function (Blueprint $table) {
            $table->id();
            $table->string('name');                // English name, e.g. "Size"
            $table->string('name_km')->nullable(); // Khmer name
            $table->string('slug')->unique();
            $table->timestamps();
        });

        // The possible values of one attribute: S, M, L / Red, Blue / 128GB...
        Schema::create('attribute_values', function (Blueprint $table) {
            $table->id();
            // Deleting an attribute removes its values (the controller first checks none is in use)
            $table->foreignId('attribute_id')->constrained()->cascadeOnDelete();
            $table->string('value');
            $table->string('value_km')->nullable();
            $table->timestamps();

            // The same value cannot exist twice for one attribute
            $table->unique(['attribute_id', 'value']);
        });

        // One buyable version of a product, e.g. "T-shirt, Size M, Red"
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('sku')->unique();
            $table->decimal('price', 10, 2)->nullable();      // null = use the product price
            $table->decimal('sale_price', 10, 2)->nullable();
            $table->unsignedInteger('stock_quantity')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Which attribute values make up a variant (one value per attribute)
        Schema::create('product_variant_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            // A value still used by a variant cannot be deleted
            $table->foreignId('attribute_value_id')->constrained()->restrictOnDelete();

            $table->unique(['variant_id', 'attribute_value_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_variant_values');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('attribute_values');
        Schema::dropIfExists('attributes');
    }
};
