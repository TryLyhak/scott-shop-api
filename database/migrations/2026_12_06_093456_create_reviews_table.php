<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');           // 1 to 5 stars
            $table->string('title', 100)->nullable();
            $table->text('comment')->nullable();
            $table->string('status', 20)->default('pending'); // pending, approved or hidden
            $table->timestamps();

            // One review per customer per product
            $table->unique(['product_id', 'user_id']);
            // Fast "approved reviews of this product" lookups
            $table->index(['product_id', 'status']);
            $table->index('status');
        });

        // Ready-made numbers for the catalog (recalculated whenever a review changes)
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('rating_average', 3, 2)->default(0);
            $table->unsignedInteger('reviews_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['rating_average', 'reviews_count']);
        });

        Schema::dropIfExists('reviews');
    }
};
