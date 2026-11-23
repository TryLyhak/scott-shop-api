<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_images', function (Blueprint $table) {
            $table->id();

            // If a product is deleted, its images are deleted too
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();

            $table->string('path');                         // file path inside Laravel Storage
            $table->string('alt_text')->nullable();         // text for accessibility and SEO
            $table->boolean('is_main')->default(false);     // the main image shown on product cards
            $table->unsignedInteger('sort_order')->default(0); // order in the gallery

            $table->timestamps();

            // Speeds up "get all images of this product, in order"
            $table->index(['product_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_images');
    }
};
